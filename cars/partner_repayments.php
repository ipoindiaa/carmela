<?php
require __DIR__ . '/repayment_rows.php';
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
