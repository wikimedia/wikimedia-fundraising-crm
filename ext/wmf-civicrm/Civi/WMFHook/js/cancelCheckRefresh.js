// After the Cancel check popup saves, refresh what it was opened from (the
// contribution view or tab) - CRM.popup only fires crmPopupFormSuccess on
// the link, it doesn't refresh anything itself.
CRM.$(function($) {
  $(document)
    .off('crmPopupFormSuccess.wmfCancelCheck')
    .on('crmPopupFormSuccess.wmfCancelCheck', 'a.wmf-cancel-check', CRM.refreshParent);
});
