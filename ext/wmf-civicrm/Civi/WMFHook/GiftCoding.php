<?php

namespace Civi\WMFHook;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\MailingProviderData;
use Civi\Api4\RelationshipCache;
use Civi\Core\Event\PostEvent;
use Civi\Core\Event\PreEvent;
use Civi\WMFHelper\ContributionSoft as ContributionSoftHelper;
use Civi\WMFHelper\Email;

class GiftCoding {

  /**
   * Channels whose donations are checked for activities.
   */
  private const OFFLINE_CHANNELS = ['Direct Mail', 'Direct Mail Upload', 'Other Offline'];

  /**
   * Gift types that don't get an appeal from having a relationship manager.
   */
  private const RELATIONSHIP_MANAGER_EXCLUDED_GIFT_TYPES = ['Matching Gift', 'Payroll Deduction'];

  /**
   * Appeal change reasons that a DAF soft credit can re-check.
   */
  private const SOFT_CREDIT_RECHECKED_CHANGE_REASONS = ['MG Engagement', 'Direct Mail', 'DAF Email', 'Relationship Manager'];

  /**
   * Implements hook_civicrm_pre::Contribution.
   *
   * If the donation has an FWM or EWM appeal, set the appeal from a matching
   * Direct Mail activity. If the donation has a replaceable appeal, set the
   * appeal from the most recent MG Engagement or Direct Mail Activity or DAF
   * mailing for the donor or a related contact or, failing that, the donor's
   * relationship manager.
   *
   * @throws \CRM_Core_Exception
   */
  public static function contributionPre(PreEvent $event): void {
    if (
      $event->action !== 'create'
      || self::isRepeatRecurringFinancialType((int) $event->getValue('financial_type_id'))
      || in_array((int) $event->getValue('contact_id'), self::getExcludedContactIDs(), TRUE)
    ) {
      return;
    }
    self::setAppealFromMatchingDirectMail($event);
    self::setAppealFromActivitiesAndMailings($event);
    self::setAppealFromRelationshipManager($event);
  }

  /**
   * @throws \CRM_Core_Exception
   */
  private static function setAppealFromMatchingDirectMail(PreEvent $event): void {
    $event->mergeValues(self::getMatchingDirectMailAppealValues(
      (int) $event->getValue('contact_id'),
      $event->getValue('Gift_Data.Channel'),
      $event->getValue('Gift_Data.Appeal'),
      $event->getValue('receive_date')
    ));
  }

  /**
   * For a Direct Mail donation with a 'WM' ending appeal, get the correct
   * appeal from the donor or a related contact if possible.
   *
   * There are two types of white mail. "White Mail' appeals means the donation
   * came in the donor's envelope, out of the blue. We handle those in
   * setAppealFromActivitiesAndMailings.
   * The other type is an appeal that ends in 'WM', which means we received the
   * donation in our reply envelope, which tells us which appeal it was, but
   * not if it was MG or not, nor which variant of the mailing it was
   * (package). Here, if we get one of those 'WM' appeals, we try to replace
   * the appeal and add the package from the associated direct mail activity.
   *
   * See https://docs.google.com/spreadsheets/d/151lpAqFm9mGaEpxhoy9IhjxmJbdClx3JSr4DRvGfNCU/edit?gid=746697981#gid=746697981
   * and https://docs.google.com/document/d/1umQnZeAFzNkaGR8sGydWk3aPrFuwRfpNJCC_o22kbvY/edit?tab=t.0#heading=h.vy2ah1z8btax
   *
   * @throws \CRM_Core_Exception
   */
  private static function getMatchingDirectMailAppealValues(int $contactID, ?string $channel, ?string $appeal, string $receiveDate): array {
    if (!in_array($channel, ['Direct Mail', 'Direct Mail Upload'], TRUE)) {
      return [];
    }
    $appeal = (string) $appeal;
    $appealEnd = substr($appeal, -3);
    if (!in_array($appealEnd, ['FWM', 'EWM'], TRUE)) {
      return [];
    }
    $baseAppeal = substr($appeal, 0, -3);
    if ($appealEnd === 'FWM') {
      $appealsToCheck = [$baseAppeal, $baseAppeal . 'MGF'];
    }
    else {
      $appealsToCheck = [$baseAppeal . 'E', $baseAppeal . 'MGE'];
    }
    $activities = self::getMatchingDirectMailActivities(self::getContactAndRelatedContactIDs($contactID), $appealsToCheck, $receiveDate);
    $matchedActivity = $activities[0] ?? NULL;
    if (!$matchedActivity) {
      return [];
    }
    foreach ($activities as $activity) {
      // Prioritize the contact's activities over related contacts'
      if (in_array($contactID, $activity['target_contact_id'], TRUE)) {
        $matchedActivity = $activity;
        break;
      }
    }
    return [
      'Gift_Data.Appeal' => $matchedActivity['direct_mail_data.direct_mail_appeal'],
      'Gift_Data.Package' => $matchedActivity['direct_mail_data.direct_mail_package'],
      'Appeal_Change_Reason.Change_Reason' => 'Appeal-specific WM',
      'Appeal_Change_Reason.Entity_Table' => 'civicrm_activity',
      'Appeal_Change_Reason.Entity_ID' => $matchedActivity['id'],
    ];
  }

  /**
   * @throws \CRM_Core_Exception
   */
  private static function setAppealFromActivitiesAndMailings(PreEvent $event): void {
    $channel = $event->getValue('Gift_Data.Channel');
    $giftType = $event->getValue('Gift_Data.Campaign');
    if (!self::isGiftCodingApplicable($channel, $giftType)) {
      return;
    }
    if (!self::isAppealReplaceable($event->getValue('Gift_Data.Appeal'))) {
      return;
    }
    $contactID = (int) $event->getValue('contact_id');
    $contactIDs = self::getContactAndRelatedContactIDs($contactID);
    $receiveDate = $event->getValue('receive_date');
    if (in_array($channel, self::OFFLINE_CHANNELS, TRUE)) {
      $activities = self::getRecentMGActivities($contactIDs, $receiveDate);
    }
    if ($giftType === 'Donor Advised Fund') {
      $mailings = self::getRecentDAFMailings($contactIDs, $receiveDate);
    }
    $event->mergeValues(self::getAppealValues($activities ?? [], $mailings ?? []));
  }

  /**
   * Set MGGO plus the year of the donation if the donor has a relationship
   * manager and the appeal wasn't set from an activity or mailing.
   *
   * @throws \CRM_Core_Exception
   */
  private static function setAppealFromRelationshipManager(PreEvent $event): void {
    if (
      !self::isAppealReplaceable($event->getValue('Gift_Data.Appeal'))
      || in_array($event->getValue('Gift_Data.Campaign'), self::RELATIONSHIP_MANAGER_EXCLUDED_GIFT_TYPES, TRUE)
    ) {
      return;
    }
    $event->mergeValues(self::getRelationshipManagerAppealValues((int) $event->getValue('contact_id'), $event->getValue('receive_date')));
  }

  /**
   * MGGO plus the year of the donation if the contact has a relationship
   * manager, otherwise nothing.
   *
   * @throws \CRM_Core_Exception
   */
  private static function getRelationshipManagerAppealValues(int $contactID, string $receiveDate): array {
    if (!self::getProspectContactID([$contactID], 'Relationship_Manager')) {
      return [];
    }
    return [
      'Gift_Data.Appeal' => 'MGGO' . date('y', strtotime($receiveDate)),
      'Appeal_Change_Reason.Change_Reason' => 'Relationship Manager',
      'Appeal_Change_Reason.Entity_Table' => 'civicrm_contact',
      'Appeal_Change_Reason.Entity_ID' => $contactID,
    ];
  }

  /**
   * Implements hook_civicrm_post::Contribution.
   *
   * Complete any scheduled MG Engagement activities, now that the donation
   * has an ID to link them to, then add a completed activity if there wasn't one.
   *
   * @throws \CRM_Core_Exception
   */
  public static function contributionPost(PostEvent $event): void {
    $contactID = (int) $event->getValue('contact_id');
    if (
      $event->action !== 'create'
      || self::isRepeatRecurringFinancialType((int) $event->getValue('financial_type_id'))
      || in_array($contactID, self::getExcludedContactIDs(), TRUE)
    ) {
      return;
    }
    if (in_array($event->getValue('Gift_Data.Channel'), self::OFFLINE_CHANNELS, TRUE)) {
      $activities = self::getRecentMGActivities(self::getContactAndRelatedContactIDs($contactID), $event->getValue('receive_date'));
      self::completeMGEngagementActivities($activities, $event->id);
    }
    self::addMGEngagementIfNone($event->id, $contactID, $event->getValue('total_amount'));
  }

  /**
   * Implements hook_civicrm_pre::ContributionSoft.
   *
   * ContributionSoft::pre creates DAF relationships from DAF soft credits,
   * which don't exist yet when contributionPre runs, so re-run the checks for
   * the donor here to pick up the newly related contacts.
   *
   * @throws \CRM_Core_Exception
   */
  public static function contributionSoftPre(PreEvent $event): void {
    // We only need to continue if this is a DAF soft credit, because that's the only one we create relationship for
    if (
      $event->action !== 'create'
      || !in_array((int) $event->getValue('soft_credit_type_id'), ContributionSoftHelper::getDonorAdvisedFundSoftCreditTypes(), TRUE)
    ) {
      return;
    }
    $contributionID = (int) $event->getValue('contribution_id');
    $softCreditContactID = (int) $event->getValue('contact_id');
    $contribution = Contribution::get(FALSE)
      ->addSelect(
        'contact_id',
        'receive_date',
        'total_amount',
        'financial_type_id',
        'Gift_Data.Channel',
        'Gift_Data.Campaign',
        'Gift_Data.Appeal',
        'Gift_Data.Package',
        'Appeal_Change_Reason.Change_Reason',
        'Appeal_Change_Reason.Entity_Table',
        'Appeal_Change_Reason.Entity_ID',
      )
      ->addWhere('id', '=', $contributionID)
      ->execute()->first();
    if (in_array($softCreditContactID, self::getExcludedContactIDs(), TRUE)) {
      return;
    }
    $donorID = in_array($contribution['contact_id'], self::getExcludedContactIDs(), TRUE) ? $softCreditContactID : $contribution['contact_id'];
    if (self::isGiftCodingApplicable($contribution['Gift_Data.Channel'], $contribution['Gift_Data.Campaign'])) {
      self::recheckSoftCreditDonation($contributionID, $contribution, $donorID, $softCreditContactID);
    }
    if (!self::isRepeatRecurringFinancialType((int) $contribution['financial_type_id'])) {
      // We don't add an MG Engagement activity for a donation more than
      // 90 days in the past, but we do update it
      $canCreate = strtotime($contribution['receive_date']) >= strtotime('-90 days', \CRM_Utils_Time::time());
      self::addMGEngagementIfNone($contributionID, $donorID, $contribution['total_amount'], $canCreate);
    }
  }

  /**
   * Re-run the appeal checks and MG Engagement completion for a donation
   * whose donor has newly related contacts.
   *
   * @throws \CRM_Core_Exception
   */
  private static function recheckSoftCreditDonation(int $contributionID, array $contribution, int $donorID, int $softCreditContactID): void {
    $contactIDs = self::getContactAndRelatedContactIDs($donorID);
    // Also include the MG Engagement activity we set the appeal from in
    // ContributionPre (and completed in ContributionPost), if any.
    if ($contribution['Appeal_Change_Reason.Change_Reason'] === 'MG Engagement') {
      $completedMGEngagementID = $contribution['Appeal_Change_Reason.Entity_ID'];
    }
    // Do the same as we did in ContributionPre and ContributionPost above
    if (in_array($contribution['Gift_Data.Channel'], self::OFFLINE_CHANNELS, TRUE)) {
      $activities = self::getRecentMGActivities($contactIDs, $contribution['receive_date'], $completedMGEngagementID ?? NULL);
      self::completeMGEngagementActivities($activities, $contributionID);
    }
    $matchingDirectMailValues = self::getMatchingDirectMailAppealValues($donorID, $contribution['Gift_Data.Channel'], $contribution['Gift_Data.Appeal'], $contribution['receive_date']);
    if ($matchingDirectMailValues) {
      Contribution::update(FALSE)
        ->addWhere('id', '=', $contributionID)
        ->setValues($matchingDirectMailValues)
        ->execute();
      return;
    }
    // We only update if appeal is replaceable or its change reason can be re-checked
    if (
      !self::isAppealReplaceable($contribution['Gift_Data.Appeal'])
      && !in_array($contribution['Appeal_Change_Reason.Change_Reason'], self::SOFT_CREDIT_RECHECKED_CHANGE_REASONS, TRUE)
    ) {
      return;
    }
    if ($contribution['Gift_Data.Campaign'] === 'Donor Advised Fund') {
      $mailings = self::getRecentDAFMailings($contactIDs, $contribution['receive_date']);
    }
    $values = self::getAppealValues($activities ?? [], $mailings ?? []);
    // Add MGGO appeal if the soft credit contact has a relationship manager,
    // only if we have no existing appeal and no other appeal to add
    if (
      !$values
      && empty($contribution['Appeal_Change_Reason.Change_Reason'])
      && !in_array($contribution['Gift_Data.Campaign'], self::RELATIONSHIP_MANAGER_EXCLUDED_GIFT_TYPES, TRUE)
    ) {
      $values = self::getRelationshipManagerAppealValues($softCreditContactID, $contribution['receive_date']);
    }
    if (array_diff_assoc($values, $contribution)) {
      Contribution::update(FALSE)
        ->addWhere('id', '=', $contributionID)
        ->setValues($values)
        ->execute();
    }
  }

  /**
   * Direct Mail & Other Offline donations are checked for activities, DAF
   * donations for DAF mailings.
   */
  private static function isGiftCodingApplicable(?string $channel, ?string $giftType): bool {
    return in_array($channel, self::OFFLINE_CHANNELS, TRUE) || $giftType === 'Donor Advised Fund';
  }

  private static function isAppealReplaceable(?string $appeal): bool {
    return in_array($appeal, [NULL, ''], TRUE) || in_array($appeal, (array) \Civi::settings()->get('wmf_replaceable_appeals'), TRUE);
  }

  private static function isRepeatRecurringFinancialType(int $financialTypeID): bool {
    $financialType = \CRM_Core_PseudoConstant::getName('CRM_Contribute_BAO_Contribution', 'financial_type_id', $financialTypeID);
    return $financialType === 'Recurring Gift - Cash';
  }

  /**
   * Get the contact and contacts related to them with relationship types per
   * setting.
   *
   * @throws \CRM_Core_Exception
   */
  protected static function getContactAndRelatedContactIDs(int $contactID): array {
    $relatedContactIDs = RelationshipCache::get(FALSE)
      ->addSelect('far_contact_id')
      ->addWhere('near_contact_id', '=', $contactID)
      ->addWhere('near_relation:name', 'IN', \Civi::settings()->get('wmf_relationship_types_for_donation_attribution'))
      ->execute()->column('far_contact_id');
    $relatedContactIDs = array_diff($relatedContactIDs, self::getExcludedContactIDs());
    return array_merge([$contactID], $relatedContactIDs);
  }

  /**
   * In settings, we have a list of contacts to ignore for gift coding.
   * For example: Paypal Giving Fund, Anonymous, Humble Bundle.
   * We ignore donations on these contacts and do not consider them
   * to be related contacts for activities, mailings, etc.
   */
  public static function getExcludedContactIDs(): array {
    return array_map('intval', array_filter(explode(',', \Civi::settings()->get('wmf_gift_coding_excluded_contacts'))));
  }

  /**
   * Mark the MG Engagement activities completed and link them to the donation
   * if not already linked.
   *
   * @throws \CRM_Core_Exception
   */
  protected static function completeMGEngagementActivities(array $activities, int $contributionID): void {
    foreach ($activities as $activity) {
      if ($activity['activity_type_id:name'] === 'Major Gifts Engagement' && $activity['status_id:name'] === 'Scheduled') {
        // Passing the activity type lets activityPre queue the notification
        $values = ['status_id:name' => 'Completed', 'activity_type_id:name' => 'Major Gifts Engagement'];
        if (!$activity['Major_Gifts_Engagement.Contribution']) {
          $values['Major_Gifts_Engagement.Contribution'] = $contributionID;
        }
        Activity::update(FALSE)
          ->setValues($values)
          ->addWhere('id', '=', $activity['id'])
          ->execute();
      }
    }
  }

  /**
   * Add a completed MG Engagement activity to a $10k+ donation that doesn't have one.
   *
   * Assigned to the donor or related contact's relationship manager or, failing
   * that, follower, if present. After the soft credit hook, an auto-created
   * activity is deleted if an existing MG Engagement activity is found, and
   * assigned if it had no assignee.
   *
   * @throws \CRM_Core_Exception
   */
  private static function addMGEngagementIfNone(int $contributionID, int $contactID, float $amount, bool $canCreate = TRUE): void {
    if ($amount < 10000) {
      return;
    }
    $activities = Activity::get(FALSE)
      ->addSelect('source_contact_id', 'target_contact_id', 'assignee_contact_id')
      ->addWhere('activity_type_id:name', '=', 'Major Gifts Engagement')
      ->addWhere('Major_Gifts_Engagement.Contribution', '=', $contributionID)
      ->execute();
    $autoCreatedIDs = [];
    foreach ($activities as $activity) {
      if (self::isAutoCreatedMGEngagement($activity)) {
        $autoCreatedIDs[] = $activity['id'];
      }
    }
    if (count($autoCreatedIDs) < $activities->count()) {
      // We have a non-auto created activity now, delete any auto-created ones
      // Any queued notification emails from the last 60s will now be no-ops
      if ($autoCreatedIDs) {
        Activity::delete(FALSE)
          ->addWhere('id', 'IN', $autoCreatedIDs)
          ->execute();
      }
      return;
    }
    $contactIDs = self::getContactAndRelatedContactIDs($contactID);
    $assigneeID = self::getProspectContactID($contactIDs, 'Relationship_Manager') ?? self::getProspectContactID($contactIDs, 'Followed_by');
    $assigneeContactIDs = $assigneeID ? [$assigneeID] : [];
    foreach ($activities as $activity) {
      // We now have an RM or follower due to the soft credit created relationship, assign it
      if (empty($activity['assignee_contact_id']) && $assigneeContactIDs) {
        Activity::update(FALSE)
          ->addValue('assignee_contact_id', $assigneeContactIDs)
          ->addWhere('id', '=', $activity['id'])
          ->execute();
      }
    }
    if (!$activities->count() && $canCreate) {
      Activity::create(FALSE)
        ->setValues([
          'activity_type_id:name' => 'Major Gifts Engagement',
          'status_id:name' => 'Completed',
          'subject' => 'Non-expected $10k+ gift',
          'source_contact_id' => \CRM_Core_BAO_Domain::getDomain()->contact_id,
          'target_contact_id' => [$contactID],
          'assignee_contact_id' => $assigneeContactIDs,
          'Major_Gifts_Engagement.Contribution' => $contributionID,
        ])->execute();
    }
  }

  /**
   * Whether addMGEngagementIfNone() created the activity: its source is the domain contact.
   */
  private static function isAutoCreatedMGEngagement(array $activity): bool {
    return $activity['source_contact_id'] === (int) \CRM_Core_BAO_Domain::getDomain()->contact_id;
  }

  /**
   * The Prospect contact reference field value of the first of the contacts that has one.
   *
   * @throws \CRM_Core_Exception
   */
  private static function getProspectContactID(array $contactIDs, string $field): ?int {
    $values = Contact::get(FALSE)
      ->addSelect("Prospect.$field")
      ->addWhere('id', 'IN', $contactIDs)
      ->addWhere("Prospect.$field", 'IS NOT EMPTY')
      ->execute()->column("Prospect.$field", 'id');
    foreach ($contactIDs as $id) {
      if (isset($values[$id])) {
        return (int) $values[$id];
      }
    }
    return NULL;
  }

  /**
   * Get appeal values from the most recent MG Engagement activity or Direct
   * Mail activity with an appeal or, failing that, the most recent DAF
   * mailing.
   *
   * MG Engagement activities without an appeal get MGGO plus the year of the
   * activity.
   *
   * @param array $activities
   *   Most recent first.
   * @param array $mailings
   *   Most recent first.
   *
   * @throws \CRM_Core_Exception
   */
  protected static function getAppealValues(array $activities, array $mailings): array {
    foreach ($activities as $activity) {
      if ($activity['activity_type_id:name'] === 'Major Gifts Engagement') {
        $appeal = $activity['Major_Gifts_Engagement.Appeal'];
        if (!$appeal) {
          $appeal = 'MGGO' . date('y', strtotime($activity['activity_date_time']));
        }
        return [
          'Gift_Data.Appeal' => $appeal,
          'Appeal_Change_Reason.Change_Reason' => 'MG Engagement',
          'Appeal_Change_Reason.Entity_Table' => 'civicrm_activity',
          'Appeal_Change_Reason.Entity_ID' => $activity['id'],
        ];
      }
      if ($activity['direct_mail_data.direct_mail_appeal']) {
        return [
          'Gift_Data.Appeal' => $activity['direct_mail_data.direct_mail_appeal'],
          'Gift_Data.Package' => $activity['direct_mail_data.direct_mail_package'],
          'Appeal_Change_Reason.Change_Reason' => 'Direct Mail',
          'Appeal_Change_Reason.Entity_Table' => 'civicrm_activity',
          'Appeal_Change_Reason.Entity_ID' => $activity['id'],
        ];
      }
    }
    if ($mailings) {
      return [
        'Gift_Data.Appeal' => $mailings[0]['mailing_identifier.Mailing_Appeal.Appeal'],
        'Appeal_Change_Reason.Change_Reason' => 'DAF Email',
        'Appeal_Change_Reason.Entity_Table' => 'civicrm_mailing',
        'Appeal_Change_Reason.Entity_ID' => $mailings[0]['mailing_identifier.id'],
      ];
    }
    return [];
  }

  /**
   * The 90 days before the donation, up to the end of the donation day.
   */
  private static function getAttributionWindow(string $receiveDate): array {
    $timestamp = strtotime($receiveDate);
    return [
      date('Y-m-d 00:00:00', strtotime('-90 days', $timestamp)),
      date('Y-m-d 23:59:59', $timestamp),
    ];
  }

  /**
   * Get Direct Mail activities for contacts in the 90 days before the
   * donation, and Major Gifts Engagement activities from 90 days before the
   * donation up to now.
   *
   * @throws \CRM_Core_Exception
   */
  protected static function getRecentMGActivities(array $contactIDs, string $receiveDate, ?int $completedMGEngagementID = NULL): array {
    [$windowStart, $windowEnd] = self::getAttributionWindow($receiveDate);
    return Activity::get(FALSE)
      ->addWhere('target_contact_id', 'CONTAINS ONE OF', $contactIDs)
      ->addWhere('activity_date_time', '>=', $windowStart)
      ->addClause('OR',
        ['AND', [
          ['activity_type_id:name', 'IN', ['Direct Mail', 'Direct Mail Upload']],
          ['status_id:name', '=', 'Completed'],
          ['activity_date_time', '<=', $windowEnd],
        ]],
        ['AND', [
          ['activity_type_id:name', '=', 'Major Gifts Engagement'],
          // If there is no $completedMGEngagementID, we are searching OR id is NULL, which is never true
          ['OR', [['status_id:name', '=', 'Scheduled'], ['id', '=', $completedMGEngagementID]]],
          ['activity_date_time', '<=', date('Y-m-d H:i:s')],
        ]]
      )
      ->addSelect(
        'activity_type_id:name',
        'status_id:name',
        'activity_date_time',
        'direct_mail_data.direct_mail_package',
        'direct_mail_data.direct_mail_appeal',
        'Major_Gifts_Engagement.Appeal',
        'Major_Gifts_Engagement.Contribution',
      )
      ->addOrderBy('activity_date_time', 'DESC')
      ->execute()->getArrayCopy();
  }

  /**
   * Get completed Direct Mail activities for contacts with one of the appeals,
   * from 3 years before the donation (but not before the start of FY2526) up
   * to the donation.
   *
   * @throws \CRM_Core_Exception
   */
  protected static function getMatchingDirectMailActivities(array $contactIDs, array $appeals, string $receiveDate): array {
    $timestamp = strtotime($receiveDate);
    return Activity::get(FALSE)
      ->addWhere('target_contact_id', 'CONTAINS ONE OF', $contactIDs)
      ->addWhere('activity_type_id:name', 'IN', ['Direct Mail', 'Direct Mail Upload'])
      ->addWhere('status_id:name', '=', 'Completed')
      ->addWhere('direct_mail_data.direct_mail_appeal', 'IN', $appeals)
      ->addWhere('activity_date_time', 'BETWEEN', [max('2025-07-01', date('Y-m-d', strtotime('-3 years', $timestamp))), $receiveDate])
      ->addSelect(
        'target_contact_id',
        'direct_mail_data.direct_mail_appeal',
        'direct_mail_data.direct_mail_package',
      )
      ->addOrderBy('activity_date_time', 'DESC')
      ->execute()->getArrayCopy();
  }

  /**
   * Get the most recent DAF Mailing for contacts where the mailing appeal contains
   * 'DAF' with a send, open or click in the 90 days before the donation.
   *
   * @throws \CRM_Core_Exception
   */
  protected static function getRecentDAFMailings(array $contactIDs, string $receiveDate): array {
    return MailingProviderData::get(FALSE)
      ->addWhere('contact_id', 'IN', $contactIDs)
      ->addWhere('event_type', 'IN', ['Sent', 'Clickstream', 'Click Through', 'Open'])
      ->addWhere('recipient_action_datetime', 'BETWEEN', self::getAttributionWindow($receiveDate))
      ->addWhere('mailing_identifier.Mailing_Appeal.Appeal', 'REGEXP BINARY', 'DAF')
      ->addSelect('mailing_identifier.id', 'mailing_identifier.Mailing_Appeal.Appeal')
      ->addOrderBy('recipient_action_datetime', 'DESC')
      ->setLimit(1)
      ->execute()->getArrayCopy();
  }

  /**
   * Implements hook_civicrm_pre::Activity.
   *
   * Notify when an existing MG Engagement activity is completed. Only edits
   * that pass the activity type are considered (the activity form, the MG
   * Engagement Mark completed SearchKit task and
   * completeMGEngagementActivities()), so other activities don't need a lookup.
   *
   * @throws \CRM_Core_Exception
   */
  public static function activityPre(PreEvent $event): void {
    if (
      $event->action !== 'edit'
      || !self::isMGEngagementType($event->getValue('activity_type_id'))
      || !self::isCompletedStatus($event->getValue('status_id'))
    ) {
      return;
    }
    $activity = Activity::get(FALSE)
      ->addSelect('status_id:name')
      ->addWhere('id', '=', $event->id)
      ->execute()->single();
    if ($activity['status_id:name'] !== 'Completed') {
      self::queueMGEngagementCompletionNotification($event->id);
    }
  }

  /**
   * Implements hook_civicrm_post::Activity.
   *
   * Notify when an MG Engagement activity is created as completed.
   *
   * @throws \CRM_Core_Exception
   */
  public static function activityPost(PostEvent $event): void {
    if (
      $event->action === 'create'
      && self::isMGEngagementType($event->getValue('activity_type_id'))
      && self::isCompletedStatus($event->getValue('status_id'))
    ) {
      self::queueMGEngagementCompletionNotification($event->id);
    }
  }

  private static function isCompletedStatus($statusID): bool {
    return (int) $statusID === (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'status_id', 'Completed');
  }

  private static function isMGEngagementType($activityTypeID): bool {
    return (int) $activityTypeID === (int) \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Major Gifts Engagement');
  }

  /**
   * Queue the notification, passing who completed the activity so they aren't
   * notified of their own change.
   *
   * The 60s delay lets soft credits saved right after the donation replace or
   * reassign an auto-created activity before the email goes out.
   */
  private static function queueMGEngagementCompletionNotification(int $activityID): void {
    \Civi::queue('email', [
      'type' => 'Sql',
      'runner' => 'task',
      'retry_limit' => 3,
      'retry_interval' => 20,
      'error' => 'abort',
    ])->createItem(new \CRM_Queue_Task(
      [self::class, 'sendMGEngagementCompletionNotification'],
      [$activityID, \CRM_Core_Session::getLoggedInContactID()],
      'Send MG Engagement completion notification for activity ' . $activityID
    ), ['weight' => 100, 'release_time' => \CRM_Utils_Time::time() + 60]);
  }

  /**
   * Notify the MG Engagement activity's assignee or its source contact (unless
   * auto-created), that it was completed, with the details of the linked
   * donation.
   *
   * @throws \CRM_Core_Exception
   */
  public static function sendMGEngagementCompletionNotification(\CRM_Queue_TaskContext $taskContext, int $activityID, ?int $completedByContactID = NULL): bool {
    $activity = Activity::get(FALSE)
      ->addSelect('source_contact_id', 'target_contact_id', 'assignee_contact_id', 'Major_Gifts_Engagement.Expected_Donation', 'Major_Gifts_Engagement.Contribution', 'Major_Gifts_Engagement.Stewardship_Completed')
      ->addWhere('id', '=', $activityID)
      ->execute()->first();
    // Deleted after the notification was queued.
    if (!$activity) {
      return TRUE;
    }
    // Just get the first contact if there is more than one target.
    $targetContactID = $activity['target_contact_id'][0] ?? NULL;
    $targetContactName = Contact::get(FALSE)
      ->addWhere('id', '=', $targetContactID)
      ->addSelect('display_name')
      ->execute()->first()['display_name'] ?? NULL;

    $activityLink = \CRM_Utils_System::url('civicrm/activity', [
      'action' => 'view',
      'id' => $activityID,
      'cid' => $targetContactID,
      'reset' => 1,
    ], TRUE, NULL, FALSE);
    $targetContactLink = \CRM_Utils_System::url('civicrm/contact/view', [
      'cid' => $targetContactID,
      'reset' => 1,
    ], TRUE, NULL, FALSE);

    $isAutoCreated = self::isAutoCreatedMGEngagement($activity);
    $emailToContactID = $activity['assignee_contact_id'][0] ?? ($isAutoCreated ? NULL : $activity['source_contact_id']);
    if ($emailToContactID && $emailToContactID === $completedByContactID) {
      // The contact who would receive the email is the contact who completed, don't email them
      return TRUE;
    }
    $toEmail = $emailToContactID ? Email::getStaffNotificationEmail($emailToContactID) : \Civi::settings()->get('wmf_mg_fallback_notification_email');

    $subject = "MG Engagement activity for {$targetContactName} completed";
    $targetContactAnchor = "<a href='{$targetContactLink}'>" . htmlspecialchars($targetContactName ?? '') . '</a>';
    $message = "<p>Your <a href='{$activityLink}'>MG Engagement activity</a> for {$targetContactAnchor} has been completed";

    if ($activity['Major_Gifts_Engagement.Contribution']) {
      $donation = Contribution::get(FALSE)
        ->addSelect('contact_id', 'contact_id.display_name', 'total_amount', 'currency', 'Gift_Data.Campaign:label')
        ->addWhere('id', '=', $activity['Major_Gifts_Engagement.Contribution'])
        ->execute()->first();
    }
    if ($donation ?? NULL) {
      $formattedAmount = \Civi::format()->money($donation['total_amount'], $donation['currency']);
      $contributionsLink = \CRM_Utils_System::url('civicrm/contact/view', [
        'cid' => $donation['contact_id'],
        'selectedChild' => 'contribute',
        'reset' => 1,
      ], TRUE, NULL, FALSE);

      // If the donation is from a different contact than the activity, add the name of the donor
      $fromClause = '';
      if ($donation['contact_id'] !== $targetContactID) {
        $donorLink = \CRM_Utils_System::url('civicrm/contact/view', [
          'cid' => $donation['contact_id'],
          'reset' => 1,
        ], TRUE, NULL, FALSE);
        $fromClause = " from <a href='{$donorLink}'>" . htmlspecialchars($donation['contact_id.display_name'] ?? '') . '</a>';
      }

      $expectedClause = '';
      if ($activity['Major_Gifts_Engagement.Expected_Donation']) {
        $formattedExpectedAmount = \Civi::format()->money($activity['Major_Gifts_Engagement.Expected_Donation'], 'USD');
        $expectedClause = " (expected {$formattedExpectedAmount})";
      }

      $subject = "Donation from {$donation['contact_id.display_name']} for {$formattedAmount}";
      $donationAnchor = "<a href='{$contributionsLink}'>{$formattedAmount}</a>";
      if ($isAutoCreated) {
        $message = "<p>We received an unexpected donation of {$donationAnchor} ({$donation['Gift_Data.Campaign:label']}) from {$targetContactAnchor}. "
          . "An <a href='{$activityLink}'>MG Engagement activity</a> has been created";
      }
      else {
        $message .= " with a donation of {$donationAnchor}{$expectedClause} of type {$donation['Gift_Data.Campaign:label']}{$fromClause}";
      }
    }
    $message .= '.';
    if ($activity['Major_Gifts_Engagement.Stewardship_Completed']) {
      $message .= ' Stewardship was completed on '
        . \CRM_Utils_Date::customFormat($activity['Major_Gifts_Engagement.Stewardship_Completed'], \Civi::settings()->get('dateformatFull')) . '.';
    }

    return self::sendEmail($taskContext, [
      'toEmail' => $toEmail,
      'from' => 'MG Engagement Bot <fr-tech+mg_engagement@wikimedia.org>',
      'subject' => $subject,
      'html' => $message . '</p>',
    ]);
  }

  public static function sendEmail(\CRM_Queue_TaskContext $taskContext, array $params): bool {
    return \CRM_Utils_Mail::send($params);
  }

}
