<?php if (!defined('APP_ROOT')) exit;
// Seznam podmínek hesla; vkládá se hned za pole s atributem data-password-rules.
// Splnění průběžně označuje app.js, závazná kontrola je v Auth::validatePasswordPolicy().
?>
<ul class="password-rules" aria-live="polite">
    <li data-rule="length">alespoň <?= Auth::PASSWORD_MIN_LENGTH ?> znaků</li>
    <li data-rule="upper">alespoň jedno velké písmeno (A–Z, bez diakritiky)</li>
    <li data-rule="lower">alespoň jedno malé písmeno (a–z, bez diakritiky)</li>
    <li data-rule="digit">alespoň jedna číslice (0–9)</li>
</ul>
