/* Run: node tests/js/pusher-shim.check.js
 * The Echo shim (resources/views/partials/pusher-init.blade.php) must never hand a browser-sent 'client-' event to
 * listen() (audit N3: client-\.ResorteNotification-event would inject HTML into the bell), must match Echo's
 * leading-dot names ('.ResorteNotification-event'), and must offer whisper() for group typing. */
const fs = require('fs');
const src = fs.readFileSync(__dirname + '/../../resources/views/partials/pusher-init.blade.php', 'utf8');
let js = src.split('<script>')[1].split('</script>')[0]
  .replace(/@if\(config\('app\.debug'\)\)[\s\S]*?@endif/, '')
  ;
// @json(...) may hold nested parens (the Reverb options): replace each call by matching its brackets
for (let i; (i = js.indexOf('@json(')) !== -1;) {
  let d = 0, j = i + 5;
  do { if (js[j] === '(') d++; else if (js[j] === ')') d--; j++; } while (d > 0);
  js = js.slice(0, i) + '"x"' + js.slice(j);
}
const channels = {};
global.document = { querySelector: () => null };
global.window = {};
global.Pusher = function () {
  return {
    connection: { bind() {} },
    subscribe(name) {
      const ch = channels[name] = { globals: [], binds: {}, sent: [],
        bind(ev, cb) { (this.binds[ev] = this.binds[ev] || []).push(cb); },
        bind_global(cb) { this.globals.push(cb); },
        trigger(ev, data) { this.sent.push([ev, data]); },
        fire(ev, data) { this.globals.forEach(cb => cb(ev, data)); (this.binds[ev] || []).forEach(cb => cb(data)); } };
      return ch;
    },
    unsubscribe() {}
  };
};
new Function(js)();
const bad = [], got = [];
const E = window.Echo;
E.private('resort-notifications.1').listen('.ResorteNotification-event', d => got.push(['notif', d]));
E.join('group.5').listen('MessageSent', d => got.push(['msg', d])).listenForWhisper('typing', d => got.push(['typing', d]));
const n = channels['private-resort-notifications.1'], g = channels['presence-group.5'];
n.fire('client-\\.ResorteNotification-event', { html: '<img onerror=x>' });
n.fire('client-ResorteNotification-event', { html: 'x' });
g.fire('client-\\MessageSent', {});
if (got.length) bad.push('client- event reached listen(): ' + JSON.stringify(got));
n.fire('ResorteNotification-event', { html: 'ok' });
if (!got.some(x => x[0] === 'notif')) bad.push('.ResorteNotification-event listener did not match the server event');
g.fire('App\\Events\\MessageSent', {});
if (!got.some(x => x[0] === 'msg')) bad.push('FQCN MessageSent no longer matches');
g.fire('client-typing', { name: 'A' });
if (!got.some(x => x[0] === 'typing')) bad.push('listenForWhisper no longer receives client-typing');
if (typeof E.join('group.6').whisper !== 'function') bad.push('whisper() missing');
E.join('group.6').whisper('typing', { name: 'B' });
if (!channels['presence-group.6'].sent.some(s => s[0] === 'client-typing')) bad.push('whisper() did not trigger client-typing');
if (bad.length) { console.error(bad.join('\n')); process.exit(1); }
console.log('ok: pusher shim drops client- events in listen(), matches .Name, whispers');
