import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

const source = await readFile(new URL('../public/assets/preview.js', import.meta.url), 'utf8');
const { paintPreview } = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`);
const image = { naturalWidth: 600, naturalHeight: 800 };
const drawn = [];
const canvas = { getContext: () => ({ fillRect() {}, drawImage: (...args) => drawn.push(args) }) };

paintPreview(canvas, image, { settings: { format: '3:4', scene: 'window' }, label: 'старая плашка' });
assert.equal(canvas.width, 1200);
assert.equal(canvas.height, 1600);
assert.deepEqual(drawn, [[image, 0, 0, 1200, 1600]]);
console.log('Preview and export canvas draws only the model image');
