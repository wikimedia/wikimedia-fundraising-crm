<?php


namespace Civi\Api4\Action\Name;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Iliaal\NameParser\Parser;

/**
 * Class Parse.
 *
 * Parse a name into component parts.
 *
 * @method $this setNames(array $names) Set names to parse.
 * @method array getNames() Get names to parse.
 */
class Parse extends AbstractAction {

  /**
   * Names to parse.
   *
   * @var array
   */
  protected $names = [];

  /**
   * @inheritDoc
   *
   * @param \Civi\Api4\Generic\Result $result
   *
   */
  public function _run(Result $result): void {
    foreach ($this->getNames() as $name) {
      $splitNames = explode(' & ', $name);
      $doubleSplitNames = [];
      foreach ($splitNames as $splitName) {
        $extraSplit = explode(' and ', $splitName);
        foreach ($extraSplit as $toUse) {
          $doubleSplitNames[] = trim($toUse);
        }
      }
      $result[$name] = $this->parseName($name);
      if (empty($result[$name]['Partner.Partner']) && !empty($doubleSplitNames[1])) {
        $result[$name]['Partner.Partner'] = $doubleSplitNames[1];
        $sharedLastName = $this->parseName($doubleSplitNames[1])['last_name'];
        if ($sharedLastName) {
          if (empty($result[$name]['first_name']) && !empty($result[$name]['last_name'])) {
            // We seem to hit this for 'Mr. Andrew and Mrs Sally Smith'
            $result[$name]['first_name'] = $result[$name]['last_name'];
            $result[$name]['last_name'] = $sharedLastName;
          }
          elseif (empty($result[$name]['last_name'])) {
            // We seem to hit this for 'Andrew and Sally Smith'
            $result[$name]['last_name'] = $sharedLastName;
          }
        }
      }
    }
  }

  /**
   * Parse the name into component parts.
   *
   * @param string $name
   *
   * @return array
   */
  protected function parseName(string $name): array {
    $parser = new Parser();
    $nameParser = $parser->parse(self::removeCurlyBraces($name));
    $partner = $nameParser->getPartner();
    $partnerField = $partner ? ['Partner.Partner' => (string) $partner] : [];

    return $partnerField + [
      'prefix_id:label' => $nameParser->getSalutations()[0] ?? '',
      'first_name' => $nameParser->getFirstname(),
      'last_name' => $nameParser->getLastname(),
      'middle_name' => strlen($nameParser->getMiddlename()) ? $nameParser->getMiddlename() : $nameParser->getInitials(),
      'nick_name' => $nameParser->getNickName(),
      'suffix_id:label' => $nameParser->getSuffix(),
    ];
  }

  /**
   * Remove curly-braced text (and stray braces) from a name.
   *
   * Names are copied into addressee_custom, which is parsed as a Smarty
   * template, so e.g. 'Mr. J{but anonymous}' would fail as an unknown tag.
   *
   * @param string $name
   *
   * @return string
   */
  public static function removeCurlyBraces(string $name): string {
    $name = preg_replace(['/\{[^{}]*\}/u', '/[{}]/u'], '', $name);
    return trim(preg_replace('/\s\s+/u', ' ', $name));
  }

}
