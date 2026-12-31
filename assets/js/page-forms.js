(function () {

    // Data schématu předává PHP v bloku <script type="application/json"> (nevykonává se, CSP ho neblokuje)
    // Odolné načtení: starší nebo poškozená data (objekt místo pole, prázdné položky) nesmí
    // shodit celý editor, jinak by se struktura formuláře nezobrazila vůbec.
    let schema = [];
    try {
        const raw = JSON.parse(document.getElementById('schema-data').textContent || '[]');
        schema = Array.isArray(raw) ? raw : (raw && typeof raw === 'object' ? Object.values(raw) : []);
    } catch (err) {
        console.error('Šablona formuláře: neplatná data schématu', err);
    }
    schema = schema.filter(f => f && typeof f === 'object');

    document.addEventListener("DOMContentLoaded", function() {
        schema.forEach(field => { if (!field.id) field.id = field.label; });
        renderPreview();
    });

    function generateId() { return 'f_' + Date.now().toString(36) + Math.random().toString(36).substr(2, 5); }

    // ---- Panel pro přidání a úpravu pole (nahrazuje řetězec vyskakovacích oken prohlížeče) ----
    const TYPE_NAMES = {
        asset_status: 'Provozní stav', photo: 'Fotografie', radio_ok_ko: 'Tlačítka OK/Závada', status_ok_ko: 'Tlačítka OK/Závada',
        radio_yes_no: 'Tlačítka Ano/Ne', numeric_limit: 'Číselné měření', number: 'Číslo', meter_reading: 'Odečet měřidla',
        textarea: 'Textová poznámka', signature: 'Podpisové pole', text: 'Text'
    };
    const DEFAULT_LABELS = { asset_status: 'Provozní stav zařízení', photo: 'Fotodokumentace' };
    const el = id => document.getElementById(id);
    let editorType = null;    // typ pole v otevřeném panelu, null = panel je zavřený
    let editedField = null;   // upravované pole, null = zakládá se nové

    function showError(id, text) {
        el(id).textContent = text;
        el(id).style.display = text ? 'block' : 'none';
    }

    function openEditor(type, field) {
        editorType = type;
        editedField = field;
        const isStatus = type === 'asset_status';
        const number = v => v === null || v === undefined ? '' : String(v).replace('.', ',');

        el('fe-title').textContent = (field ? 'Upravit pole: ' : 'Nové pole: ') + (TYPE_NAMES[type] || type);
        el('fe-label').value = field ? field.label || '' : DEFAULT_LABELS[type] || '';
        el('fe-required').checked = isStatus || (field ? !!field.required : type !== 'textarea' && type !== 'photo');
        el('fe-required').disabled = isStatus;
        el('fe-min').value = field ? number(field.min) : '';
        el('fe-max').value = field ? number(field.max) : '';
        el('fe-unit').value = field ? field.unit || '' : type === 'meter_reading' ? 'm3' : '';
        el('fe-defect').value = field ? field.defect_value || '' : '';
        document.querySelectorAll('#field-editor [data-types]').forEach(row => {
            row.style.display = row.dataset.types.split(' ').includes(type) ? '' : 'none';
        });
        el('fe-save').textContent = field ? 'Potvrdit úpravu' : 'Přidat pole';
        showError('fe-error', '');
        showError('form-error', '');
        el('field-editor').style.display = 'block';
        el('field-editor').scrollIntoView({ block: 'nearest' });
        el('fe-label').focus();
    }

    function closeEditor() {
        editorType = editedField = null;
        el('field-editor').style.display = 'none';
        showError('form-error', '');
    }

    function addField(type) { openEditor(type, null); }
    function editField(index) { if (schema[index]) openEditor(schema[index].type, schema[index]); }

    // Číselný limit: desetinná čárka i tečka, prázdné = bez limitu (null), nesmysl = undefined
    function readLimit(id) {
        const value = el(id).value.replace(/\s/g, '').replace(',', '.');
        if (value === '') return null;
        return /^[+-]?(\d+\.?\d*|\.\d+)$/.test(value) ? parseFloat(value) : undefined;
    }

    function saveField() {
        if (!editorType) return;
        const fail = (id, text) => { showError('fe-error', text); el(id).focus(); };
        const label = el('fe-label').value.trim();
        if (label === '') return fail('fe-label', 'Zadejte název pole.');

        const values = { label: label, required: el('fe-required').checked };
        if (editorType === 'numeric_limit') {
            values.min = readLimit('fe-min');
            values.max = readLimit('fe-max');
            if (values.min === undefined) return fail('fe-min', 'Minimum musí být číslo, např. 7,2, nebo prázdné.');
            if (values.max === undefined) return fail('fe-max', 'Maximum musí být číslo, např. 7,2, nebo prázdné.');
            if (values.min !== null && values.max !== null && values.min > values.max) return fail('fe-min', 'Minimum nesmí být větší než maximum.');
        }
        if (editorType === 'numeric_limit' || editorType === 'meter_reading') values.unit = el('fe-unit').value.trim();
        if (editorType === 'radio_yes_no') values.defect_value = el('fe-defect').value;

        if (editedField) {
            Object.assign(editedField, values);
        } else {
            schema.push(Object.assign({ id: generateId(), type: editorType, min: null, max: null, unit: '' }, values));
        }
        closeEditor();
        renderPreview();
    }

    // Enter v panelu potvrdí pole, neodešle celou šablonu; Esc panel zavře
    el('field-editor').addEventListener('keydown', e => {
        if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); saveField(); }
        if (e.key === 'Escape') closeEditor();
    });

    // U Ano/Ne určuje, která odpověď znamená závadu (this = roletka v náhledu)
    function setDefectValue(value) {
        const field = schema[parseInt(this.dataset.index, 10)];
        if (!field) return;
        field.defect_value = value === 'Ano' || value === 'Ne' ? value : '';
        if (field === editedField) el('fe-defect').value = field.defect_value;
        renderPreview();
    }

    function removeField(index) {
        if (schema[index] === editedField) closeEditor();
        schema.splice(index, 1);
        renderPreview();
    }

    function moveField(index, direction) {
        if (direction === 'up' && index > 0) {
            let temp = schema[index - 1]; schema[index - 1] = schema[index]; schema[index] = temp;
        } else if (direction === 'down' && index < schema.length - 1) {
            let temp = schema[index + 1]; schema[index + 1] = schema[index]; schema[index] = temp;
        }
        renderPreview();
    }

    function renderPreview() {
        const previewArea = document.getElementById('preview-area');
        const hiddenInput = document.getElementById('schema_json');
        
        if (schema.length === 0) {
            previewArea.innerHTML = '<em style="color: var(--text-muted);">Zatím nejsou přidána žádná pole.</em>';
            hiddenInput.value = '[]';
            return;
        }

        let html = '';
        // Vnitřní escapování HTML ve vykresleném náhledu
        const esc = (v) => String(v === null || v === undefined ? '' : v).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
        schema.forEach((field, index) => {
            let icon = 'rule';
            if(field.type === 'textarea') icon = 'edit_note';
            if(field.type === 'signature') icon = 'draw';
            if(field.type === 'numeric_limit') icon = 'straighten';
            if(field.type === 'meter_reading') icon = 'speed';
            if(field.type === 'radio_yes_no') icon = 'toggle_on';
            if(field.type === 'asset_status') icon = 'power_settings_new';
            if(field.type === 'photo') icon = 'photo_camera';

            let extraInfo = '';
            if (field.type === 'numeric_limit') {
                extraInfo = ` <span style="color: var(--warning); font-size:0.85em;">[Min: ${field.min != null ? esc(field.min) : 'neomezeno'}, Max: ${field.max != null ? esc(field.max) : 'neomezeno'} ${esc(field.unit)}]</span>`;
            } else if (field.type === 'meter_reading') {
                extraInfo = ` <span style="color: var(--info); font-size:0.85em;">[Odečet: ${esc(field.unit)}]</span>`;
            }

            if (field.type === 'radio_yes_no') {
                const options = [['', 'žádnou odpověď'], ['Ano', 'odpověď Ano'], ['Ne', 'odpověď Ne']].map(o =>
                    `<option value="${o[0]}"${(field.defect_value || '') === o[0] ? ' selected' : ''}>${o[1]}</option>`).join('');
                extraInfo = `<label style="display: block; margin-top: 6px; font-size: 0.85em; color: var(--text-muted);">Závadu hlásit pro: <select data-change="setDefectValue" data-index="${index}" style="padding: 4px;">${options}</select></label>`;
            }

            let requiredStar = field.required ? '<span style="color: var(--danger); font-weight: bold; margin-left: 4px;">*</span>' : '';

            let safeLabel = esc(field.label);

            html += `
                <div style="padding: 10px; border: 1px solid var(--border-color); margin-bottom: 10px; border-radius: 4px; display: flex; justify-content: space-between; align-items: center; background: var(--card-bg);">
                    <div style="color: var(--text-main);">
                        <span class="material-symbols-outlined" style="vertical-align: middle; color: var(--text-muted); font-size: 1.2em;">${icon}</span>
                        <strong>${safeLabel}</strong>${requiredStar}${extraInfo}
                    </div>
                    <div style="display: flex; gap: 5px;">
                        <button type="button" data-action="moveField" data-args='[${index},"up"]' style="background: none; border: none; color: var(--text-muted); cursor: pointer;"><span class="material-symbols-outlined">arrow_upward</span></button>
                        <button type="button" data-action="moveField" data-args='[${index},"down"]' style="background: none; border: none; color: var(--text-muted); cursor: pointer;"><span class="material-symbols-outlined">arrow_downward</span></button>
                        <button type="button" data-action="editField" data-args='[${index}]' style="background: none; border: none; color: var(--info); cursor: pointer; margin-left: 5px;"><span class="material-symbols-outlined">edit</span></button>
                        <button type="button" data-action="removeField" data-args='[${index}]' style="background: none; border: none; color: var(--danger); cursor: pointer; margin-left: 5px;"><span class="material-symbols-outlined">close</span></button>
                    </div>
                </div>
            `;
        });
        
        previewArea.innerHTML = html;
        hiddenInput.value = JSON.stringify(schema);
    }

    function validateForm() {
        const error = editorType ? 'Nejdřív potvrďte, nebo zrušte rozepsané pole.' : schema.length === 0 ? 'Formulář musí obsahovat alespoň jedno pole.' : '';
        showError('form-error', error);
        return error === '';
    }

    window.CMMS_ACTIONS = window.CMMS_ACTIONS || {};
    Object.assign(window.CMMS_ACTIONS, { addField: addField, editField: editField, saveField: saveField, closeEditor: closeEditor, setDefectValue: setDefectValue, removeField: removeField, moveField: moveField, validateForm: validateForm });
})();
