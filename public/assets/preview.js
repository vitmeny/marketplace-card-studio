let cachedSource;
let cachedImage;

export async function preparePreview(version) {
    if (cachedSource !== version.url) {
        const image = new Image();
        image.src = version.url;
        cachedSource = version.url;
        cachedImage = image.decode().then(() => image).catch(error => {
            if (cachedSource === version.url) cachedSource = undefined;
            throw error;
        });
    }
    return cachedImage;
}

export function paintPreview(canvas, image, version) {
    canvas.width = 1200;
    canvas.height = version.settings.format === '3:4' ? 1600 : 1200;
    const { width, height } = canvas;
    const context = canvas.getContext('2d');
    const scale = Math.min(width / image.naturalWidth, height / image.naturalHeight);
    const imageWidth = image.naturalWidth * scale;
    const imageHeight = image.naturalHeight * scale;
    context.fillStyle = version.settings.color ?? { white: '#fff', gray: '#e6e4e5', beige: '#e8dccd' }[version.settings.scene] ?? '#e8e3db';
    context.fillRect(0, 0, width, height);
    context.imageSmoothingQuality = 'high';
    context.drawImage(image, (width - imageWidth) / 2, (height - imageHeight) / 2, imageWidth, imageHeight);
}

export function downloadPreview(canvas, filename) {
    canvas.toBlob(blob => {
        if (!blob) return;
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = filename;
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }, 'image/png');
}
