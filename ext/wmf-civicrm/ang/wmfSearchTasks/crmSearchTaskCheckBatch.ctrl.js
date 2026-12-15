(function(angular, $) {
  "use strict";

  // Only uses ids[0]: task is restricted to one record via 'number' => '=== 1'
  // in wmf_civicrm_civicrm_searchKitTasks().
  angular.module('wmfSearchTasks').controller('crmSearchTaskCheckBatch', function($scope, crmApi4, searchTaskBaseTrait) {
    const ts = $scope.ts = CRM.ts('wmf_civicrm');
    const ctrl = angular.extend(this, $scope.model, searchTaskBaseTrait);

    ctrl.running = false;
    ctrl.result = null;
    ctrl.error = null;

    // action is 'validate' or 'diagnose' - diagnose also compares the audit file.
    ctrl.check = function(action) {
      ctrl.running = action;
      ctrl.result = ctrl.error = null;
      crmApi4('Batch', action, {where: [['id', '=', ctrl.ids[0]]]}).then((result) => {
        ctrl.result = result[0] || {};
        // Validate gives one explanation, diagnose a list of summary lines.
        ctrl.summary = ctrl.result.summary || [ctrl.result.skipped || ctrl.result.explanation || ts('Batch totals match.')];
        ctrl.running = false;
      }, (error) => {
        ctrl.error = error.error_message || ts('An error occurred.');
        ctrl.running = false;
      });
    };

    // Refresh the search, as validate can change the batch status.
    ctrl.done = function() {
      if (ctrl.result) {
        this.close();
      }
      else {
        this.cancel();
      }
    };

  });
})(angular, CRM.$);
