<script>
{literal}
CRM.$(function($) {
  CRM.renderEOY = function () {
    CRM.api4('EOYEmail', 'render', {
      contactID: CRM.vars.coreForm.contact_id,
      dateRelative: CRM.$('#date_range_relative').val(),
      startDateTime : CRM.$('#date_range_low').val(),
      endDateTime : CRM.$('#date_range_high').val()
    }).then(function(results) {
      for (key in results) {
        CRM.$('#eoy_message_message').html(results[key]['html']);
        CRM.$('#eoy_message_subject').html(results[key]['subject']);
        break;
      }

    }, function(failure) {
      CRM.$('#eoy_message_message').html(failure['error_message']);
    })
  }
  CRM.$('#date_range_relative').on('change', function(e) {
    CRM.renderEOY();
  });
  CRM.$('#date_range_low').on('change', function(e) {
    CRM.renderEOY();
  });
  CRM.$('#date_range_high').on('change', function(e) {
    CRM.renderEOY();
  });

});

{/literal}
</script>

{if $isEmailable}
  <div class="crm-submit-buttons">
  {include file="CRM/common/formButtons.tpl" location="top"}
  </div>
  {* DatePickerRangejs clears text inputs two levels up from the relative select, so keep it nested *}
  <div class="crm-section">
    <div>
      {include file="CRM/Core/DatePickerRange.tpl" fieldName="date_range" hideRelativeLabel=1}
    </div>
  </div>

  <p>{ts}Submitting this form will send a summary email to{/ts} {$form.email.html}</p>
  <div>
      {ts}All contributions associated with contacts sharing this contact's primary email address will be included.{/ts}
      {ts}The name & language from the contact with the most recent donation will be used.{/ts}
  </div>
  <hr>
  <h2>Message preview</h2>
  <div id="eoy_message_subject">{$subject}</div>
  <div id="eoy_message_message">{$message}</div>

  {* FOOTER *}
  <div class="crm-submit-buttons">
  {include file="CRM/common/formButtons.tpl" location="bottom"}
  </div>
{else}
  <p>{$errorText}</p>
{/if}
