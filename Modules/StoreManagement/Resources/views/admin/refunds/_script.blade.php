<script>
    "use strict";
    // Who pays decides what the store is given back and what the rider owes: suggested, and free to change.
    // The same rules as StoreRefundService::suggestCredit and suggestCharge.
    document.querySelectorAll('.refund-decision').forEach(function (form) {
        const el = form.elements, d = form.dataset, items = parseFloat(d.items), fee = parseFloat(d.fee);
        const pay = form.querySelector('.refund-who'), credit = form.querySelector('.refund-credit'), charge = form.querySelector('.refund-charge');
        const suggest = function () {
            const amount = parseFloat(el['amount'].value) || 0, who = el['bearer'].value, feeBack = d.failed === '1' && d.feeOnStore === '0';
            pay.style.display = amount >= 1 ? '' : 'none';
            el['bearer'].required = amount >= 1;
            el['note'].required = amount < 1;
            credit.style.display = who === 'rider' || who === 'eride' || (feeBack && who === 'store') ? '' : 'none';
            charge.style.display = who === 'rider' ? '' : 'none';
            if (who === 'store') {
                el['credit'].value = feeBack ? Math.round(Math.min(fee, Math.max(0, amount - items))) : 0;
            } else {
                el['credit'].value = Math.round(d.moved === '1' ? amount : Math.min(amount, items));
            }
            el['charge'].value = who === 'rider' ? Math.round(amount * parseFloat(d.riderPercent) / 100) : 0;
        };
        el['amount'].addEventListener('input', suggest);
        el['bearer'].addEventListener('change', suggest);
        form.querySelectorAll('button[data-amount]').forEach(function (b) {
            b.addEventListener('click', function () { el['amount'].value = b.dataset.amount; suggest(); });
        });
        suggest();
    });
</script>
