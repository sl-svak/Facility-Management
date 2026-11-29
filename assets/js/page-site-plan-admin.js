/**
 * Správa situace: vrstvy se před odesláním sbalí do jednoho JSON pole
 * (velké výkresy mají stovky vrstev a jednotlivá pole by překročila max_input_vars).
 */
(function () {
'use strict';

function collect() {
    const rows = [];
    document.querySelectorAll('#splanLayerTable tbody tr[data-id]').forEach(tr => {
        const f = name => tr.querySelector('[data-f="' + name + '"]');
        const color = f('color');
        rows.push({
            id: parseInt(tr.getAttribute('data-id'), 10),
            sort: parseInt(f('sort').value, 10) || 0,
            name: f('name').value,
            group: f('group').value,
            color: color.hasAttribute('data-empty') ? '' : color.value,
            visible: f('visible').checked,
            panel: f('panel').checked
        });
    });
    const out = document.getElementById('splanLayersJson');
    if (out) out.value = JSON.stringify(rows);
    return true;
}

// barva, kterou uživatel změní, už není "prázdná"
document.addEventListener('input', e => {
    if (e.target.matches && e.target.matches('#splanLayerTable input[type=color]')) e.target.removeAttribute('data-empty');
});

const filter = document.getElementById('splanLayerFilter');
if (filter) filter.addEventListener('input', () => {
    const q = filter.value.trim().toLowerCase();
    document.querySelectorAll('#splanLayerTable tbody tr[data-id]').forEach(tr => {
        tr.style.display = !q || tr.getAttribute('data-filter').includes(q) ? '' : 'none';
    });
});

window.CMMS_ACTIONS = window.CMMS_ACTIONS || {};
window.CMMS_ACTIONS.splanCollectLayers = collect;
})();
