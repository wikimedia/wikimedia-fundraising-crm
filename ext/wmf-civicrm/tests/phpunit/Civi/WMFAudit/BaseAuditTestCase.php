<?php

namespace Civi\WMFAudit;

use Civi\Api4\Generic\Result;
use Civi\Api4\WMFAudit;
use Civi\WMFEnvironmentTrait;
use Civi\WMFQueueTrait;
use Civi\FinanceIntegration\Connection;
use Civi\Test\EntityTrait;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use League\Csv\Exception;
use League\Csv\Reader;
use League\Csv\UnavailableStream;
use SmashPig\Core\ConfigurationException;
use SmashPig\Core\DataStores\QueueWrapper;
use SmashPig\CrmLink\Messages\SourceFields;
use PHPUnit\Framework\TestCase;

class BaseAuditTestCase extends TestCase {
  use WMFEnvironmentTrait;
  use WMFQueueTrait;
  use EntityTrait;

  protected string $auditFileBaseDirectory = '';

  protected string $gateway;

  /**
   * Nest audit files to parse in the incoming directory layout.
   *
   * @var bool
   */
  protected bool $useIncomingDirectory = TRUE;

  /**
   * @var \GuzzleHttp\Client
   */
  protected Client $mockApiClient;

  /**
   * Requests the mocked Intacct client has been sent.
   *
   * @var array
   */
  protected array $container = [];

  /**
   * @var array
   */
  protected array $webResponses = [];

  /**
   * Where this test's journal files are written - see setUp().
   */
  private string $intactFilesDirectory = '';

  public function setUp(): void {
    // This sets the working log directory to the CiviCRM upload directory.
    // It is found under sites/default/files/civicrm/upload & is web-writable,
    // outside of git, and somewhat durable.
    $this->setSetting('wmf_audit_directory_working_log', \CRM_Core_Config::singleton()->uploadDir);
    $this->setSetting('wmf_audit_directory_payments_log', __DIR__ . '/data/logs/');
    $this->setAuditBaseDirectory();
    parent::setUp();
    // Each test writes its journal files to a directory of its own, so drafts
    // left by another test can't send a run to Intacct to check them.
    $this->intactFilesDirectory = rtrim($this->getTempDir(), '/');
    $this->setSetting('wmf_audit_intact_files', $this->intactFilesDirectory);
    $this->setSetting('intacct_allowed_upload_folders', [$this->intactFilesDirectory]);
  }

  public function tearDown(): void {
    if ($this->intactFilesDirectory && is_dir($this->intactFilesDirectory)) {
      foreach (glob($this->intactFilesDirectory . '/*') ?: [] as $file) {
        unlink($file);
      }
      rmdir($this->intactFilesDirectory);
    }
    Connection::resetTestClient();
    Connection::resetTestXmlClient();
    $this->restoreMovedReconFiles();
    parent::tearDown();
  }

  /**
   * A test that lets a recon file actually get archived (isMoveCompletedFile
   * true) leaves it gzipped in the fixture's completed/ directory and
   * deleted from incoming/ - since these are real filesystem moves against
   * git fixtures, not something git itself will restore between runs.
   *
   * Undo that here so the fixture is back in incoming/ for the next run,
   * regardless of whether the test passed or failed.
   */
  protected function restoreMovedReconFiles(): void {
    if (!$this->auditFileBaseDirectory || !is_dir($this->auditFileBaseDirectory)) {
      return;
    }
    $gzFiles = array_merge(
      glob($this->auditFileBaseDirectory . '/*/completed/*.gz') ?: [],
      glob($this->auditFileBaseDirectory . '/*/*/completed/*.gz') ?: []
    );
    foreach ($gzFiles as $gzFile) {
      $incomingDir = preg_replace('#/completed$#', '/incoming', dirname($gzFile));
      if (!is_dir($incomingDir)) {
        mkdir($incomingDir, 0770, TRUE);
      }
      file_put_contents($incomingDir . '/' . basename($gzFile, '.gz'), gzdecode(file_get_contents($gzFile)));
      unlink($gzFile);
    }
  }

  /**
   * Queue one Intacct REST response.
   */
  protected function addWebResponse(array $result, $meta = []): void {
    $this->webResponses[] = new Response(200,
      ['Content-Type' => 'application/json'],
      json_encode([
        'ia::result' => $result,
        'ia::meta' => $meta,
      ])
    );
  }

  /**
   * Queue the five responses one journal push makes: look for an existing
   * journal, post the new one, fetch it back for its web url, fetch its
   * details, then fetch its lines to check the totals against the csv.
   */
  protected function addBatchWebResponses($total = '30.00'): void {
    $lines = [
      [
        'id' => '1001',
        'txnType' => 'Debit',
        'txnAmount' => $total,
        'journalEntry.id' => '123456',
        'currency' => ['txnCurrency' => 'USD', 'exchangeRate' => 1],
      ],
      [
        'id' => '1002',
        'txnType' => 'Credit',
        'txnAmount' => $total,
        'journalEntry.id' => '123456',
        'currency' => ['txnCurrency' => 'USD', 'exchangeRate' => 1],
      ],
    ];
    $this->addWebResponse([]);
    $this->addWebResponse(['id' => 123]);
    $this->addWebResponse([['id' => 123, 'webURL' => 'https://example.org']], ['totalCount' => 1]);
    $this->addWebResponse(['txnNumber' => 456, 'lines' => $lines]);
    $this->addWebResponse($lines);
  }

  /**
   * Point both Intacct transports at the queued responses.
   *
   * The XML gateway is intercepted as well as the REST one: each successful
   * journal push writes a process log through it, and without a mock that
   * would be a live call whenever real FINANCE_OAUTH constants happen to be
   * configured. Its content does not matter - PushProcessLog does not parse
   * the response.
   */
  protected function mockIntacct(): void {
    $this->container = [];
    $handlerStack = HandlerStack::create(new MockHandler($this->webResponses));
    $handlerStack->push(Middleware::history($this->container));
    $this->mockApiClient = new Client(['handler' => $handlerStack]);
    Connection::setTestClient($this->mockApiClient);
    Connection::setTestXmlClient(new Client([
      'handler' => HandlerStack::create(new MockHandler(array_fill(0, 10, new Response(200, [], '<response>success</response>')))),
    ]));
  }

  protected function setAuditDirectory(string $subDir): void {
    $directory = $this->auditFileBaseDirectory . DIRECTORY_SEPARATOR . $subDir . DIRECTORY_SEPARATOR;
    $this->setSetting('wmf_audit_directory_audit', $directory);
  }

  /**
   * @param string $directory
   * @param string $fileName
   * @return Reader
   */
  public function getRows(string $directory, string $fileName): array {
    if ($this->useIncomingDirectory) {
      $this->setAuditDirectory($directory);
    }
    // First let's have a process to create some TransactionLog entries.
    $incomingDirectory = $this->getIncomingPath($directory);
    $file = $incomingDirectory . $fileName;
    try {
      $csv = Reader::from($file, 'r');
      $csv->setHeaderOffset(0);
    } catch (Exception $e) {
      $this->fail('Failed to read csv' . $file . ': ' . $e->getMessage());
    }
    $rows = [];
    foreach ($csv as $row) {
      $rows[] = $row;
    }
    return $rows;
  }

  /**
   * @return void
   */
  public function processQueues(): void {
    $this->processDonationsQueue();
    $this->processContributionTrackingQueue();
    $this->processRefundQueue();
    $this->processSettleQueue();
    $this->processContributionTrackingQueue();
  }

  /**
   * @param string $directory
   *
   * @return string
   */
  public function getIncomingPath(string $directory): string {
    $nestedPath = $this->useIncomingDirectory ? $directory . DIRECTORY_SEPARATOR . $this->gateway . DIRECTORY_SEPARATOR . 'incoming' . DIRECTORY_SEPARATOR : '';
    return $this->auditFileBaseDirectory . DIRECTORY_SEPARATOR . $nestedPath;
  }

  /**
   * Specify that our test audit files are in directories but without the gateway/incoming/ layer.
   *
   * @param string $directory
   *
   * @return void
   */
  public function specifyFlatDirectoryStructure(string $directory): void {
    $this->useIncomingDirectory = FALSE;
    if (str_starts_with($directory, DIRECTORY_SEPARATOR)) {
      $this->auditFileBaseDirectory = $directory;
    }
    else {
      $this->setAuditBaseDirectory();
      $this->auditFileBaseDirectory .= DIRECTORY_SEPARATOR . $directory;
    }
    $this->setSetting('wmf_audit_directory_audit', $this->auditFileBaseDirectory);
  }

  /**
   * @return void
   */
  public function setAuditBaseDirectory(): void {
    $this->auditFileBaseDirectory = __DIR__ . '/data/' . ucfirst($this->gateway);
  }

  /**
   * Create a temporary directory and return the name
   *
   * @return string|boolean directory path if creation was successful, or false
   */
  protected function getTempDir() {
    $tempFile = tempnam(sys_get_temp_dir(), 'wmfDrupalTest_');
    if (file_exists($tempFile)) {
      unlink($tempFile);
    }
    if (!mkdir($tempFile) && !is_dir($tempFile)) {
      throw new \RuntimeException(sprintf('Directory "%s" was not created', $tempFile));
    }
    if (is_dir($tempFile)) {
      return $tempFile . '/';
    }
    return FALSE;
  }

  protected function assertMessages(array $expectedMessages): void {
    try {
      foreach ($expectedMessages as $queueName => $expected) {
        $actual = [];
        $queue = QueueWrapper::getQueue($queueName);
        while (TRUE) {
          $message = $queue->pop();
          if ($message === NULL) {
            break;
          }
          SourceFields::removeFromMessage($message);
          $actual[] = $message;
        }
        // As we often declare the expected in a dataProvider they may not be
        // known during test set up so only check if they are in the expected array.
        foreach ($expected as $index => $message) {
          unset($actual[$index]['contribution_tracking'], $actual[$index]['transaction_details']);
          if (!array_key_exists('contribution_id', $message)) {
            unset($actual[$index]['contribution_id']);
            unset($actual[$index]['parent_contribution_id']);
          }
          if (array_key_exists('backend_processor', $actual[$index])) {
            $expected[$index] += array_fill_keys([
              'backend_processor',
              'backend_processor_txn_id',
            ], NULL);
          }
        }
        $this->assertEquals($expected, $actual);
      }
    }
    catch (ConfigurationException $e) {
      $this->fail('SmashPig configuration problem :' . $e->getMessage());
    }
  }

  /**
   * Run the audit process.
   */
  protected function runAuditor($fileName = NULL, string $gatewayAccountString = '', bool $isMakeMissing = FALSE, string $forceCreateReference = '', bool $isMoveCompletedFile = FALSE): Result {
    try {
      $result = WMFAudit::parse()
        ->setGateway($this->gateway)
        ->setIncomingDirectory($this->useIncomingDirectory ? '' : $this->auditFileBaseDirectory)
        ->setFile((string) $fileName)
        ->setGatewayAccountString($gatewayAccountString)
        ->setSettleMode('queue')
        ->setIsMoveCompletedFile($isMoveCompletedFile)
        ->setIsMakeMissing($isMakeMissing)
        ->setForceCreateReference($forceCreateReference ?: NULL)
        ->execute();
      foreach ($result as $item) {
        $this->ids['Batch'][$item['settlement_batch_reference']] = $item['id'];
      }
      return $result;
    }
    catch (\CRM_Core_Exception $e) {
      $this->fail($e->getMessage());
    }
  }

  /**
   * @param string $directory
   * @param string $fileName
   */
  public function prepareForAuditProcessing(string $directory, string $fileName): void {
    $rows = $this->getRows($directory, $fileName);
    foreach ($rows as $row) {
      $this->createTransactionLog($row);
    }
  }

  public function createTransactionLog(array $row): void {
  }

  /**
   * @param string $directory
   * @param string $fileName
   * @param string $batchName
   *
   * @return array
   */
  public function runAuditBatch(string $directory, string $fileName, string $batchName = '', string $gatewayAccountString = '', bool $isMakeMissing = FALSE, string $forceCreateReference = ''): array {
    $this->prepareForAuditProcessing($directory, $fileName);

    $auditResult['batch'] = $this->runAuditor($fileName, $gatewayAccountString, $isMakeMissing, $forceCreateReference);
    $this->processQueues();
    if ($batchName) {
      try {
        $auditResult['validate'] = WMFAudit::generateBatch(FALSE)
          ->setBatchPrefix($batchName)
          ->setIsOutputCsv(TRUE)
          ->setEmailSummaryAddress('test@example.org')
          ->execute();
      }
      catch (\CRM_Core_Exception $e) {
        $this->fail($e->getMessage());
      }

      foreach ($auditResult['validate'] as $row) {
        $this->assertEquals(0, array_sum($row['validation']), print_r(array_filter($row), TRUE));
        foreach ($row['csv'] ?? [] as $details) {
          try {
            $rows = Reader::from($details['file'])->setHeaderOffset(0)->getRecords();
          }
          catch (UnavailableStream|Exception $e) {
            $this->fail('failed to read csv' . $details['file'] . ': ' . $e->getMessage());
          }
          foreach ($rows as $line) {
            $this->assertGreaterThanOrEqual(0, $line['DEBIT']);
            $this->assertGreaterThanOrEqual(0, $line['CREDIT']);
          }
        }
      }
    }
    return (array) $auditResult;
  }

}
