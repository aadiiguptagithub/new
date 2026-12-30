// A phone photo is 4 to 12 MB. The studio stores it about 2000 pixels wide, so a big one is made smaller in the browser
// before it is sent: it goes quickly on a site's weak network and never meets the server's size limit. An iPhone HEIC
// photo becomes a JPG where the browser can read it; where it cannot, the server says what to do.

const BIG_BYTES = 3 * 1024 * 1024;
const LONGEST_SIDE = 2560;

const isHeic = (file) => /\.(heic|heif)$/i.test(file.name) || /^image\/hei[cf]/i.test(file.type);
const needsWork = (file) => isHeic(file) || (file.size > BIG_BYTES && /^image\/(jpeg|png|webp)$/i.test(file.type));

async function smaller(file) {
    try {
        const picture = await createImageBitmap(file, { imageOrientation: 'from-image' });
        const scale = Math.min(1, LONGEST_SIDE / Math.max(picture.width, picture.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(picture.width * scale));
        canvas.height = Math.max(1, Math.round(picture.height * scale));
        const pen = canvas.getContext('2d');
        pen.fillStyle = '#fff';
        pen.fillRect(0, 0, canvas.width, canvas.height);
        pen.drawImage(picture, 0, 0, canvas.width, canvas.height);
        picture.close();
        const blob = await new Promise((done) => { canvas.toBlob(done, 'image/jpeg', 0.86); });
        if (!blob || (blob.size >= file.size && !isHeic(file))) return file;
        return new File([blob], `${file.name.replace(/\.[^.]+$/, '')}.jpg`, { type: 'image/jpeg', lastModified: file.lastModified });
    } catch {
        // Not readable here: it is sent as it is and the server decides.
        return file;
    }
}

/** Every photo field marked data-shrink-photos, also one that is added to the page later. */
export function initializePhotoShrink() {
    document.addEventListener('change', async (event) => {
        const input = event.target;
        if (!(input instanceof HTMLInputElement) || input.type !== 'file' || !input.hasAttribute('data-shrink-photos') || event.detail?.shrunk) return;
        const picked = [...input.files];
        if (!picked.some(needsWork) || typeof createImageBitmap !== 'function') return;
        // The form's own listeners wait for the smaller files.
        event.stopImmediatePropagation();
        input.setCustomValidity('Preparing the photo. One moment…');
        const ready = new DataTransfer();
        for (const file of picked) {
            // One at a time: a phone has little memory for several opened photos.
            ready.items.add(needsWork(file) ? await smaller(file) : file);
        }
        input.setCustomValidity('');
        input.files = ready.files;
        input.dispatchEvent(new CustomEvent('change', { bubbles: true, detail: { shrunk: true } }));
    }, true);
}
