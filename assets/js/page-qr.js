// Čtečka QR kódů. Používá jen čtecí část knihovny html5-qrcode (třídu Html5Qrcode);
// ovládání a hlášky jsou vlastní, protože hotové rozhraní knihovny je jen v angličtině.
(function () {
    const el = id => document.getElementById(id);
    const startBtn = el('qr-start');
    const stopBtn = el('qr-stop');
    const fileInput = el('qr-file');
    const reader = new Html5Qrcode('qr-reader', { formatsToSupport: [Html5QrcodeSupportedFormats.QR_CODE], verbose: false });
    let done = false; // kód už byl přečten, stránka se přesměrovává
    let busy = false; // kamera se právě spouští nebo zastavuje, nebo se čte obrázek

    // Vlastnost reader.isScanning se nastavuje až po vykreslení obrazu, stav platí hned po spuštění
    function isRunning() {
        return reader.getState() !== Html5QrcodeScannerState.NOT_STARTED;
    }

    function show(text, isError) {
        el('qr-status').textContent = text;
        el('qr-status').style.color = isError ? 'var(--danger)' : 'var(--text-muted)';
    }

    function setState(isBusy) {
        busy = isBusy;
        startBtn.disabled = stopBtn.disabled = fileInput.disabled = isBusy;
        startBtn.style.display = isRunning() ? 'none' : '';
        stopBtn.style.display = isRunning() ? '' : 'none';
    }

    // Kód obsahuje buď celou webovou adresu, nebo jen samotný HASH z databáze. Z adresy se použije jen
    // HASH a otevře se vždy tento web, aby podvržená nálepka neodvedla technika na cizí stránku.
    function deviceHash(text) {
        if (!/^[a-z][a-z0-9+.-]*:/i.test(text)) return text;
        try { return new URL(text).searchParams.get('hash') || ''; } catch (e) { return ''; }
    }

    async function onCode(text) {
        if (done) return; // kamera může tentýž kód ohlásit vícekrát
        const hash = deviceHash(text.trim());
        if (!hash) {
            show('Tento QR kód nepatří žádnému zařízení v systému.', true);
            return;
        }
        done = true;
        show('Kód načten, otevírám zařízení…', false);
        if (navigator.vibrate) navigator.vibrate([150]);
        try { if (isRunning()) await reader.stop(); } catch (e) { /* stránka se stejně opouští */ }

        window.location.href = 'index.php?page=scan&hash=' + encodeURIComponent(hash);
    }

    function cameraError(error) {
        const text = String((error && error.name) || '') + ' ' + String((error && error.message) || error);
        if (/NotAllowed|Permission/i.test(text)) return 'Přístup ke kameře není povolený. Povolte ho v nastavení prohlížeče u této stránky a zkuste to znovu.';
        if (/NotFound|Overconstrained|DevicesNotFound/i.test(text)) return 'Kamera nebyla nalezena. Můžete vybrat obrázek s QR kódem.';
        if (/NotReadable|TrackStart/i.test(text)) return 'Kameru nejde spustit, možná ji používá jiná aplikace. Zavřete ji a zkuste to znovu.';
        if (/secure context|not supported/i.test(text)) return 'Prohlížeč kameru nezpřístupnil. Otevřete stránku přes https nebo použijte jiný prohlížeč.';
        return 'Kameru se nepodařilo spustit. Zkuste to znovu, nebo vyberte obrázek s QR kódem.';
    }

    async function startCamera() {
        if (busy || done || isRunning()) return;
        setState(true);
        show('Spouštím kameru… Pokud se prohlížeč zeptá, povolte přístup.', false);
        try {
            await reader.start(
                { facingMode: 'environment' }, // zadní kamera telefonu, na počítači jakákoli
                {
                    fps: 10,
                    aspectRatio: 1.0,
                    qrbox: (width, height) => {
                        const size = Math.max(50, Math.floor(Math.min(width, height) * 0.75));
                        return { width: size, height: size };
                    }
                },
                onCode,
                () => {} // v aktuálním snímku kód není
            );
            // Knihovna hlásí spuštění dřív, než běží obraz. Vypnutí v té chvíli by ji nechalo v rozbitém stavu.
            for (let i = 0; i < 50 && !reader.isScanning && !done; i++) await new Promise(r => setTimeout(r, 100));
            if (!done) show('Namiřte kameru na QR kód zařízení.', false);
        } catch (error) {
            show(cameraError(error), true);
        }
        setState(false);
    }

    async function stopCamera() {
        if (busy || !isRunning()) return;
        setState(true);
        try { await reader.stop(); } catch (e) { /* kamera už neběží */ }
        show('Kamera je vypnutá.', false);
        setState(false);
    }

    fileInput.addEventListener('change', async () => {
        const file = fileInput.files[0];
        if (!file || busy || done) return;
        setState(true);
        try { if (isRunning()) await reader.stop(); } catch (e) { /* kamera už neběží */ }
        show('Hledám QR kód v obrázku…', false);
        let text = null;
        try {
            text = await scanImage(file);
        } catch (e) {
            show('V obrázku se nepodařilo najít QR kód. Zkuste ostřejší snímek zblízka.', true);
        }
        fileInput.value = ''; // stejný soubor jde vybrat znovu
        setState(false);
        if (text) onCode(text);
    });

    // Knihovna načítá soubor přes adresu blob:, kterou zabezpečení webu (CSP, img-src) nepovoluje.
    // Místo povolení v .htaccess jí na okamžik volání podstrčíme obrázek jako povolenou adresu data:.
    async function scanImage(file) {
        const dataUrl = await new Promise((resolve, reject) => {
            const fileReader = new FileReader();
            fileReader.onload = () => resolve(fileReader.result);
            fileReader.onerror = reject;
            fileReader.readAsDataURL(file);
        });
        const original = URL.createObjectURL;
        let result;
        try {
            URL.createObjectURL = () => dataUrl;
            result = reader.scanFile(file, false); // adresu si knihovna vyžádá hned při volání
        } finally {
            URL.createObjectURL = original;
        }
        return result;
    }

    startBtn.addEventListener('click', startCamera);
    stopBtn.addEventListener('click', stopCamera);
    setState(false);

    // Kdo už kameru dříve povolil, nemusí na nic klikat
    if (navigator.permissions && navigator.permissions.query) {
        navigator.permissions.query({ name: 'camera' })
            .then(result => { if (result.state === 'granted') startCamera(); })
            .catch(() => {}); // prohlížeč dotaz na kameru nezná, zůstává tlačítko
    }
})();
