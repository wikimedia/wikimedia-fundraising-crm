(function(angular, $, _) {
  "use strict";

  angular.module('wmfCancelCheck', CRM.angRequires('wmfCancelCheck'));

  // Warn up front if the contribution can't be cancelled here - the same
  // rule is enforced on submit by Civi\WMFHook\CancelCheckForm::onValidate().
  // Defaults (cancel date, reversal amount) are set in its onPrefill().
  angular.module('wmfCancelCheck').controller('WmfCancelCheckCtrl', function($scope, crmApi4) {
    const ts = CRM.ts('wmf_civicrm');
    const ctrl = this;
    ctrl.loaded = false;
    ctrl.error = null;
    const getID = () => (($scope.afform.getData('Contribution1')[0] || {}).fields || {}).id;

    const unwatch = $scope.$watch(getID, (id) => {
      if (!id) {
        return;
      }
      unwatch();
      crmApi4('Contribution', 'get', {
        select: ['contribution_status_id:name'],
        where: [['id', '=', id]],
      }, 0).then((record) => {
        if (!['Completed', 'Cancelled'].includes((record || {})['contribution_status_id:name'])) {
          ctrl.error = ts('Only completed contributions can be cancelled here.');
        }
        ctrl.loaded = true;
      });
    });
  });

})(angular, CRM.$, CRM._);
