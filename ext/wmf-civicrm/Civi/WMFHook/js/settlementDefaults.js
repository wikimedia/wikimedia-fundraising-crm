// Defaults for the finance fields made enterable on a new contribution.
// elements maps APIv4 field names (eg contribution_settlement.settlement_date)
// to form element ids.
CRM.wmfSettlementDefaults = function(elements) {
  const $ = CRM.$;
  const field = (name) => elements[name] ? $('#' + elements[name]) : $();
  const fillIfEmpty = ($el, value) => {
    if ($el.length && !$el.val() && value) {
      $el.val(value).trigger('change');
    }
  };

  // When a batch reference is entered, fill any empty settlement fields -
  // from the batch if it exists, otherwise from the contribution itself.
  field('contribution_settlement.settlement_batch_reference').on('change', function() {
    const reference = $(this).val().trim();
    if (!reference) {
      return;
    }
    const currency = $('#currency').val();
    const fill = (batch) => {
      const settlementCurrency = batch['batch_data.settlement_currency'] || currency;
      fillIfEmpty(field('contribution_settlement.settlement_date'), batch['batch_data.settlement_date'] || $('#receive_date').val());
      fillIfEmpty(field('contribution_settlement.settlement_currency'), settlementCurrency);
      // The amount is only known if it was received in the settlement currency.
      if (settlementCurrency === currency) {
        fillIfEmpty(field('contribution_settlement.settled_donation_amount'), $('#total_amount').val());
      }
      // Settled fees are stored negative. The original currency comes from
      // source (eg 'EUR 15.25') - the fee is only in USD if that is USD or unset.
      const originalCurrency = ($('#source').val() || '').trim().substring(0, 3).toUpperCase();
      const fee = parseFloat(($('#fee_amount').val() || '').replace(/,/g, ''));
      if ((!originalCurrency || originalCurrency === 'USD') && fee) {
        fillIfEmpty(field('contribution_settlement.settled_fee_amount'), (-fee).toFixed(2));
      }
    };
    CRM.api4('Batch', 'get', {
      select: ['batch_data.settlement_date', 'batch_data.settlement_currency'],
      where: [['name', '=', reference]],
    }).then((batches) => fill(batches[0] || {}), () => fill({}));
  });
};
