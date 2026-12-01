/* Run: node tests/js/wai-markdown-links.check.js
 * Audit N4: a WAI answer may only render a clickable link to this site; any other host shows as plain text. */
function node(tag) { return { tag, children: [], textContent: '', appendChild(c) { this.children.push(c); return c; } }; }
global.location = { href: 'https://hr.example.test/resort/dashboard', origin: 'https://hr.example.test' };
global.document = {
  createElement: t => node(t),
  createTextNode: t => ({ tag: '#text', textContent: t }),
  addEventListener() {},
};
global.window = {};
require('../../public/resorts_assets/js/wai-markdown.js');
const bad = [];
function run(s) { const p = node('p'); window.WaiMd.mdInline(p, s); return p.children; }
let out = run('See [the leave page](https://hr.example.test/resort/leave) now');
if (!out.some(c => c.tag === 'a' && c.href === 'https://hr.example.test/resort/leave')) bad.push('same-origin link should be an <a>');
out = run('Click [here](https://evil.example.com/login) please');
if (out.some(c => c.tag === 'a')) bad.push('other-host link must not be an <a>');
if (!out.some(c => c.tag === '#text' && c.textContent === 'here (https://evil.example.com/login)')) bad.push('other-host link should show label + address as text');
out = run('[x](http://hr.example.test.evil.com/a)');
if (out.some(c => c.tag === 'a')) bad.push('look-alike host must not be an <a>');
if (bad.length) { console.error(bad.join('\n')); process.exit(1); }
console.log('ok: wai-markdown links');
