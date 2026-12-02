(function(angular, $) {
  "use strict";

  // Only uses ids[0]: task is restricted to one record via 'number' => '=== 1'
  // in wmf_civicrm_civicrm_searchKitTasks().
  angular.module('wmfSearchTasks').controller('crmSearchTaskEditSettlementFields', function($scope, crmApi4, searchTaskBaseTrait) {
    const ts = $scope.ts = CRM.ts('wmf_civicrm');
    const ctrl = angular.extend(this, $scope.model, searchTaskBaseTrait);

    ctrl.entityTitle = ctrl.getEntityTitle();
    ctrl.fields = [
      {name: 'contribution_settlement.settlement_batch_reference', label: ts('Settlement Batch Reference')},
      {name: 'contribution_settlement.settlement_batch_reversal_reference', label: ts('Settlement Batch Reference for Reversal')},
      {name: 'contribution_settlement.settlement_date', label: ts('Settlement Date')},
      {name: 'contribution_settlement.settlement_currency', label: ts('Settlement Currency')},
      {name: 'contribution_settlement.settled_donation_amount', label: ts('Settled Donation Amount')},
      {name: 'contribution_settlement.settled_fee_amount', label: ts('Settled Fee Amount')},
      {name: 'contribution_settlement.settled_reversal_amount', label: ts('Settled Reversal Amount')},
      {name: 'contribution_settlement.settled_fee_reversal_amount', label: ts('Settled Fee Reversal Amount')},
    ];
    ctrl.initialValues = {};
    ctrl.values = {};
    ctrl.loaded = false;

    crmApi4('Contribution', 'get', {
      select: ctrl.fields.map((field) => field.name),
      where: [['id', '=', ctrl.ids[0]]],
    }).then((result) => {
      const record = result[0] || {};
      ctrl.fields.forEach((field) => {
        ctrl.initialValues[field.name] = ctrl.values[field.name] = record[field.name] ?? '';
      });
      ctrl.loaded = true;
    });

    ctrl.save = () => {
      const values = {};
      ctrl.fields.forEach((field) => {
        const value = ctrl.values[field.name] ?? '';
        if (value !== ctrl.initialValues[field.name]) {
          values[field.name] = value;
        }
      });
      ctrl.start({values: values});
    };

    ctrl.onSuccess = () => {
      CRM.alert(ts('Successfully updated %1.', {1: ctrl.entityTitle}), ts('Saved'), 'success');
      ctrl.close();
    };

    ctrl.onError = () => {
      CRM.alert(ts('An error occurred while attempting to update %1.', {1: ctrl.entityTitle}), ts('Error'), 'error');
      ctrl.cancel();
    };

  });
})(angular, CRM.$);
