<?php

namespace Civi\WMFHook;

use Civi\Test;
use Civi\Test\HeadlessInterface;
use PHPUnit\Framework\TestCase;

/**
 * @group headless
 */
class QuickFormTest extends TestCase implements HeadlessInterface {

  public function setUpHeadless(): Test\CiviEnvBuilder {
    return Test::headless()->installMe(__DIR__)->apply();
  }

  public function testProcessorLinkIsEscaped(): void {
    $form = new \CRM_Core_Form();
    $form->assign('payments', [['trxn_id' => 'ADYEN x"onmouseover="alert(1)"&<b>']]);
    QuickForm::preProcess('CRM_Contribute_Form_ContributionView', $form);
    $this->assertStringEndsWith(
      '.adyen.com/ca/ca/accounts/showTx.shtml?pspReference=x%22onmouseover%3D%22alert%281%29%22%26%3Cb%3E&amp;txType=Payment"'
      . ' target="_blank">ADYEN x&quot;onmouseover=&quot;alert(1)&quot;&amp;&lt;b&gt;</a>',
      $form->getTemplateVars('payments')[0]['trxn_id']
    );
  }

}
