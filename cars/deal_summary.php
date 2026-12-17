<?php
require_once __DIR__.'/deal_math.php';
if (!$dealReport['partnerships'] || !in_array($dealReport['status'],['SOLD','PENDING_PAYMENT'],true)) return;
$terms = loadDeal($db,$businessId,$id);
if (!$terms && $gujaratiRepayments) return;
?>
<section class="card-body">
<h3>ભાગીદારીનો અંતિમ હિસાબ · Settlement worksheet</h3>
<p>માત્ર ગણતરી. આ રકમો લેજરમાં પોસ્ટ થતી નથી. અગાઉ નોંધેલો ખર્ચ ફરી ઉમેરશો નહીં.</p>
<?php if (!$gujaratiRepayments && $canEditFunding): ?>
<form method="post">
<?= csrfField() ?><input type="hidden" name="action" value="save_deal_terms">
<label>Tiranga commission included in sale (₹)
<input class="form-control" type="number" min="0" step="0.01" required name="retained" value="<?= clean($terms['commission'] ?? 0) ?>"></label>
<?php foreach ($dealReport['partnerships'] as $person): $pid=$person['partner_id']; ?>
<fieldset><legend><?= clean($person['partner_name']) ?></legend>
<label>Partner-paid expenses (₹)<input class="form-control" type="number" min="0" step="0.01" required name="paid_cost[<?= clean($pid) ?>]" value="<?= clean($terms['partners'][$pid]['expense'] ?? 0) ?>"></label>
<label>Agreed profit share (%)<input class="form-control" type="number" min="0" max="100" step="0.0001" required name="deal_share[<?= clean($pid) ?>]" value="<?= clean($terms['partners'][$pid]['share'] ?? $person['profit_share_pct']) ?>"></label>
</fieldset>
<?php endforeach; ?>
<button class="btn btn-primary">Save &amp; calculate</button>
</form>
<?php endif; ?>
<?php if ($terms):
try { $deal=calculateDeal($dealReport,$terms); }
catch (Exception $error) { echo '<p>'.clean($error->getMessage()).'</p></section>'; return; }
?>
<p>કમિશન બાદ વેચાણ <?= formatAmount($deal['net']) ?> − કુલ પડતર <?= formatAmount($deal['cost']) ?> = વહેંચવાનો નફો / નુકસાન <?= formatAmount($deal['pool']) ?></p>
<div class="scroll table-container"><table><thead><tr><th>નામ</th><th>મૂડી</th><th>ખર્ચ</th><th>નફો</th><th>કમિશન</th><th>કુલ હક</th><th>કાર સાથે જોડાયેલી ચુકવણી</th><th>બાકી</th></tr></thead><tbody>
<?php foreach ($deal['rows'] as $key=>[$name,$capital,$expense,$profit,$fee]):
    $total=round($capital+$expense+$profit+$fee,2);
    $paid=0;
    foreach ($repayments as $payment) {
        if ($payment['partner_id']===$key) $paid+=$payment['capital']+$payment['profit'];
    }
?>
<tr><th><?= clean($name) ?></th>
<?php foreach ([$capital,$expense,$profit,$fee,$total] as $number): ?><td><?= formatAmount($number) ?></td><?php endforeach; ?>
<td><?= $key==='business'?'—':formatAmount($paid) ?></td><td><?= $key==='business'?'—':formatAmount($total-$paid) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
