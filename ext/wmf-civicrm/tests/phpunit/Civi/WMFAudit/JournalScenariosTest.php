<?php

namespace Civi\WMFAudit;

use Civi\Api4\Action\WMFAudit\GenerateJournalScenarios;
use Civi\Api4\Contact;
use Civi\Api4\WMFAudit;

/**
 * docs/journal-scenarios is generated from the journal code - this fails
 * when a change to the journals hasn't been regenerated into it.
 *
 * @group WmfAudit
 */
class JournalScenariosTest extends BaseAuditTestCase {

  protected string $gateway = '';

  /**
   * Regenerate with wmf-cv api4 WMFAudit.generateJournalScenarios isWrite=1.
   *
   * @throws \CRM_Core_Exception
   */
  public function testDocsAreCurrent(): void {
    $files = WMFAudit::generateJournalScenarios(FALSE)->execute()->first()['files'];
    $this->assertEquals(['scenarios.json', 'journal-scenarios.md', 'intacct_journals.html'], array_keys($files));
    foreach ($files as $name => $content) {
      $this->assertStringEqualsFile(GenerateJournalScenarios::getDocsDirectory() . '/' . $name, $content, "docs/journal-scenarios/$name is out of date - regenerate with wmf-cv api4 WMFAudit.generateJournalScenarios isWrite=1");
    }
    $this->assertEquals(0, Contact::get(FALSE)->addWhere('source', '=', 'WMFAudit.generateJournalScenarios')->execute()->count(), 'The scenario data is deleted');
  }

}
