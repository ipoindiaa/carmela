<?php
// Shared read-only detail. Profit applications already have a car; never
// assign the entire combined journal to each car involved in a payout.
$repayments = $db->fetchAll(
    "SELECT j.id, j.entry_date, j.reference_no, p.name, p.id partner_id,
            SUM(x.capital) capital, SUM(x.profit) profit, MAX(x.inferred) inferred
     FROM (
        SELECT e.id, l.amount capital, 0 profit, e.car_id IS NULL inferred
        FROM journal_entries e
        JOIN partners owner ON owner.business_id=e.business_id AND owner.id=e.partner_id
        JOIN journal_lines l ON l.journal_entry_id=e.id AND l.account_id=owner.capital_account_id AND l.entry_type='DR'
        WHERE e.business_id=? AND e.entry_type_id=? AND e.transaction_type IN ('PARTNER_WITHDRAW','PARTNER_SETTLEMENT')
          AND (e.car_id=? OR (e.car_id IS NULL AND ? = (
              SELECT CASE WHEN COUNT(DISTINCT cp.car_id)=1
                       AND MAX(cp.funding_amount)>=l.amount
                       AND MAX(e.narration REGEXP CONCAT('(^|[^0-9])',RIGHT(c.registration_no,4),'([^0-9]|$)'))=1
                       THEN MIN(cp.car_id) END
              FROM car_partnerships cp JOIN cars c ON c.id=cp.car_id AND c.business_id=cp.business_id
              WHERE cp.business_id=e.business_id AND cp.partner_id=e.partner_id
                AND cp.status='ACTIVE' AND cp.funding_amount>0 AND RIGHT(c.registration_no,4) REGEXP '^[0-9]{4}$'
                AND c.status IN ('SOLD','PENDING_PAYMENT') AND c.sold_date<=e.entry_date
          )))
        UNION ALL
        SELECT a.journal_entry_id, 0, a.applied_amount, 0
        FROM partner_settlement_applications a
        JOIN partner_profit_settlements s ON s.id=a.partner_profit_settlement_id AND s.business_id=a.business_id
        WHERE a.business_id=? AND s.car_id=? AND s.status<>'REVERSED' AND a.direction='PAYABLE'
     ) x JOIN journal_entries j ON j.id=x.id
     JOIN partners p ON p.id=j.partner_id AND p.business_id=j.business_id
     WHERE j.business_id=? AND j.status='POSTED' AND j.is_reversal=0
     GROUP BY j.id,j.entry_date,j.reference_no,p.name,p.id
     ORDER BY j.entry_date,j.reference_no",
    [$businessId, systemEntryTypeId('PARTNER_TOTAL_SETTLEMENT'), $id, $id, $businessId, $id, $businessId]
);
if (!$repayments) return;
?>
<div class="table-container scroll">
<table>
<caption><?= $gujaratiRepayments ? 'પાર્ટનરને ચૂકવેલ રકમ' : 'Partner repayments' ?></caption>
<thead><tr><?php foreach ($gujaratiRepayments ? ['તારીખ','એન્ટ્રી','પાર્ટનર','મૂડી અને ખર્ચ પરત','નફો ચૂકવ્યો','કુલ'] : ['Date','Entry','Partner','Capital and costs repaid','Profit paid','Total'] as $heading): ?>
<th><?= $heading ?></th><?php endforeach; ?></tr></thead>
<tbody>
<?php foreach ($repayments as $payment): ?>
<tr><td><?= clean(formatDate($payment['entry_date'])) ?></td>
<td><a href="../transactions/view.php?id=<?= urlencode($payment['id']) ?>"><?= clean($payment['reference_no']) ?></a></td>
<td><?= clean($payment['name']) ?><?php if ($payment['inferred']): ?><br><small><?= $gujaratiRepayments ? 'તે તારીખે એકમાત્ર વેચાયેલી કાર પરથી અનુમાન' : 'Capital inferred from sole sold car on payment date' ?></small><?php endif; ?></td>
<?php foreach ([$payment['capital'], $payment['profit'], $payment['capital'] + $payment['profit']] as $value): ?>
<td class="text-right amount"><?= formatAmount($value) ?></td>
<?php endforeach; ?></tr>
<?php endforeach; ?>
</tbody></table>
</div>
