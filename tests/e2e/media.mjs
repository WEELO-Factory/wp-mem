import { readFileSync } from 'node:fs';

// Minimal valid binary assets so uploads pass WordPress MIME inspection and browser rendering.
export const PNG_BYTES = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK3cAAAAASUVORK5CYII=',
    'base64'
);

export const PDF_BYTES = Buffer.from(
    '%PDF-1.4\n' +
        '1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n' +
        '2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n' +
        '3 0 obj<</Type/Page/MediaBox[0 0 200 200]/Parent 2 0 R>>endobj\n' +
        'xref\n0 4\n0000000000 65535 f \n0000000009 00000 n \n0000000052 00000 n \n0000000101 00000 n \n' +
        'trailer<</Size 4/Root 1 0 R>>\nstartxref\n170\n%%EOF\n'
);

// A quarter-second, silent 32x32 VP8 clip. Verify the browser can decode it.
export const VIDEO_BYTES = readFileSync(new URL('./media/blue.webm', import.meta.url));

function makeWavBytes() {
    const dataLen = 1600;
    const wav = Buffer.alloc(44 + dataLen);
    wav.write('RIFF', 0);
    wav.writeUInt32LE(36 + dataLen, 4);
    wav.write('WAVEfmt ', 8);
    wav.writeUInt32LE(16, 16);
    wav.writeUInt16LE(1, 20);
    wav.writeUInt16LE(1, 22);
    wav.writeUInt32LE(8000, 24);
    wav.writeUInt32LE(8000, 28);
    wav.writeUInt16LE(1, 32);
    wav.writeUInt16LE(8, 34);
    wav.write('data', 36);
    wav.writeUInt32LE(dataLen, 40);
    wav.fill(128, 44);
    return wav;
}

export const WAV_BYTES = makeWavBytes();
