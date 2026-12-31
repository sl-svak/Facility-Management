(function () {
function openEditModal(id, period, warning, assetName) {
    document.getElementById('edit_id').value = id;
    document.getElementById('edit_period').value = period;
    document.getElementById('edit_warning').value = warning;
    document.getElementById('editAssetName').textContent = assetName;
    document.getElementById('editModal').style.display = 'flex';
}

// ---- Výběr více zařízení pro nový plán ----
const byId = id => document.getElementById(id);
const boxes = Array.from(document.querySelectorAll('#plan-assets input[type="checkbox"]'));
// Hledání nerozlišuje velikost písmen ani háčky a čárky
const plain = text => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/\s+/g, ' ').trim();

function refreshAssets() {
    const template = byId('plan-template').value;
    const query = plain(byId('plan-filter').value);
    let shown = 0;
    boxes.forEach(box => {
        const row = box.closest('label');
        const planned = template !== '' && box.dataset.planned.split(' ').includes(template);
        if (planned) box.checked = false;
        box.disabled = planned;
        row.querySelector('.asset-planned').hidden = !planned;
        row.hidden = !plain(row.querySelector('span').textContent).includes(query);
        if (!row.hidden) shown++;
    });
    byId('plan-empty').hidden = shown > 0;
    updateCount();
}

function updateCount() {
    const checked = boxes.filter(box => box.checked);
    const hidden = checked.filter(box => box.closest('label').hidden).length;
    byId('plan-count').textContent = 'Vybráno zařízení: ' + checked.length + (hidden ? ' (z toho ' + hidden + ' mimo zobrazené)' : '');
    if (checked.length) byId('plan-error').style.display = 'none';
}

function selectShownAssets(select) {
    boxes.forEach(box => { if (!box.disabled && !box.closest('label').hidden) box.checked = select; });
    updateCount();
}

function validatePlanForm() {
    if (boxes.some(box => box.checked)) return true;
    byId('plan-error').textContent = 'Vyberte aspoň jedno zařízení.';
    byId('plan-error').style.display = 'block';
    return false;
}

byId('plan-template').addEventListener('change', refreshAssets);
byId('plan-filter').addEventListener('input', refreshAssets);
// Enter v hledání nesmí odeslat celý formulář
byId('plan-filter').addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
byId('plan-assets').addEventListener('change', updateCount);
refreshAssets(); // prohlížeč mohl po návratu zpět obnovit dřívější výběr

window.CMMS_ACTIONS = window.CMMS_ACTIONS || {};
Object.assign(window.CMMS_ACTIONS, { openEditModal, selectShownAssets, validatePlanForm });
})();
