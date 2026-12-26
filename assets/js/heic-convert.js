// Běží ve skrytém rámu assets/heic-convert.html. Přijme soubor HEIC od aplikace a vrátí JPEG.
window.addEventListener('message', async function (e) {
    if (e.origin !== window.location.origin || e.source !== window.parent || !e.data || !e.data.file) return;
    const id = e.data.id;
    try {
        const result = await heic2any({ blob: e.data.file, toType: 'image/jpeg', quality: 0.8 });
        e.source.postMessage({ id: id, blob: Array.isArray(result) ? result[0] : result }, e.origin);
    } catch (err) {
        e.source.postMessage({ id: id, error: String((err && err.message) || err) }, e.origin);
    }
});
