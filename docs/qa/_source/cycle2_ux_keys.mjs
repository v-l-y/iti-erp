/** Keyboard-only driver of the UX probes: every step is a key press; the page is only read, never clicked, filled or focused by script. */
const READ = () => {
  const e = document.activeElement;
  if (!e || e === document.body) return { body: true, name: '' };
  const r = e.getBoundingClientRect();
  const dialogs = [...document.querySelectorAll('[role=dialog]')];
  const top = dialogs.at(-1);
  const labelled = (e.getAttribute('aria-labelledby') || '').split(' ').map((id) => document.getElementById(id)?.innerText || '').join(' ').trim();
  const name = (e.getAttribute('aria-label') || labelled || e.labels?.[0]?.innerText || e.innerText || e.getAttribute('placeholder') || '').replace(/\s+/g, ' ').trim();
  const mid = document.elementFromPoint(Math.min(innerWidth - 1, Math.max(0, r.left + r.width / 2)), Math.min(innerHeight - 1, Math.max(0, r.top + r.height / 2)));
  return {
    id: e.id, tag: e.tagName, role: e.getAttribute('role') || '', type: e.type || '', name: name.slice(0, 120), text: (e.innerText || e.value || '').trim().slice(0, 120),
    expanded: e.getAttribute('aria-expanded'), disabled: Boolean(e.disabled), focusVisible: e.matches(':focus-visible'),
    inDialog: top ? top.contains(e) : null, dialog: top?.getAttribute('aria-labelledby') ? document.getElementById(top.getAttribute('aria-labelledby'))?.innerText : null,
    region: e.closest('[role=dialog]') ? 'dialog' : e.closest('header') ? 'header' : e.closest('main') ? 'main' : e.closest('aside') ? 'navigation' : 'page',
    formY: Math.round(r.top - (e.closest('form')?.getBoundingClientRect().top ?? 0)), form: e.closest('form') ? e.closest('form').id || 'form' : '',
    x: Math.round(r.left), y: Math.round(r.top), w: Math.round(r.width), h: Math.round(r.height),
    inView: r.width > 0 && r.bottom > 0 && r.top < innerHeight && r.right > 0 && r.left < innerWidth, uncovered: Boolean(mid && (e.contains(mid) || mid.contains(e))), cover: mid ? `${mid.tagName}.${String(mid.className).slice(0, 50)}` : '',
  };
};
// The look of the focused control: its own and its two wrappers' outline, border, shadow and fill (PrimeVue draws a Select's or a menu item's focus on a wrapper).
const LOOK = () => {
  const look = (e) => { const out = []; for (let n = e, i = 0; n && i < 3; n = n.parentElement, i += 1) { const c = getComputedStyle(n); out.push([c.outlineStyle === 'none' ? '' : `${c.outlineWidth} ${c.outlineColor}`, c.borderColor, c.boxShadow, c.backgroundColor].join('|')); } return out.join(' / '); };
  const active = document.activeElement;
  const menuItem = active?.getAttribute('role') === 'menu' ? active.querySelector('.p-focus') : null;
  const previous = window.__qaLast;
  const result = previous?.node?.isConnected ? { changed: look(previous.node) !== previous.look || Boolean(previous.item), name: previous.name } : null;
  window.__qaLast = active && active !== document.body ? { node: active, look: look(active), item: Boolean(menuItem), name: active.id || (active.getAttribute('aria-label') || active.innerText || active.tagName).trim().slice(0, 50) } : null;
  return result;
};

export class Keys {
  constructor(page) { this.page = page; this.stops = []; this.presses = 0; this.noIndicator = new Set(); this.indicatorChecked = 0; this.lost = []; this.hidden = []; }
  at() { return this.page.evaluate(READ); }
  async press(key, times = 1) { for (let i = 0; i < times; i += 1) { await this.page.keyboard.press(key); this.presses += 1; } }
  async type(text) { await this.page.keyboard.type(text); this.presses += text.length; }
  /** Colour transitions and closing panels finish first, so a control is judged by its final look. */
  settle() { return this.page.evaluate(async () => { await new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r))); await Promise.race([Promise.allSettled(document.getAnimations().filter((a) => a.effect?.getTiming().iterations !== Infinity).map((a) => a.finished)), new Promise((r) => setTimeout(r, 1500))]); }); }
  /** One Tab stop: where the focus is, whether it is in view, and whether the control just left had a visible indicator. */
  async step(key = 'Tab') {
    await this.press(key);
    await this.settle();
    const here = await this.at();
    const left = await this.page.evaluate(LOOK);
    if (left) { this.indicatorChecked += 1; if (!left.changed) this.noIndicator.add(left.name); }
    if (here.body) this.lost.push(this.stops.at(-1)?.name || 'start');
    else if (!here.inView || !here.uncovered) this.hidden.push(`${here.id || here.name}@${here.x},${here.y} ${here.w}x${here.h} under ${here.cover}`);
    this.stops.push(here);
    return here;
  }
  /** Tab (or Shift+Tab) until the control matches; fails instead of reaching it another way. */
  async to(match, { key = 'Tab', max = 160 } = {}) {
    const test = typeof match === 'function' ? match : typeof match === 'string' ? (s) => s.id === match : (s) => match.test(s.name);
    let here = await this.at();
    if (!here.body && test(here)) return here;
    for (let i = 0; i < max; i += 1) { here = await this.step(key); if (!here.body && test(here)) return here; }
    throw new Error(`Not reachable with ${key} in ${max} presses: ${match}; last ${JSON.stringify(here).slice(0, 300)}`);
  }
  /** Opens the focused Select with the keyboard and chooses the option with the arrow keys. */
  async choose(match, option, opts) {
    await this.to(match, opts);
    await this.press('ArrowDown');
    await this.page.locator('[role=listbox]').first().waitFor({ state: 'visible' });
    await this.pick(option);
  }
  async pick(option, max = 60) {
    for (let i = 0; i < max; i += 1) {
      const current = await this.page.evaluate(() => {
        const id = document.activeElement?.getAttribute('aria-activedescendant');
        return (id && document.getElementById(id)?.innerText.trim()) || '';
      });
      if (option.test(current)) {
        await this.press('Enter');
        await this.page.locator('[role=listbox]').first().waitFor({ state: 'hidden' });
        return current;
      }
      await this.press('ArrowDown');
      await this.page.waitForTimeout(15);
    }
    throw new Error(`Option ${option} not reached`);
  }
  async enter(match, text, opts) { await this.to(match, opts); await this.press('Control+a'); await this.type(text); }
  async activate(match, opts, key = 'Enter') { const s = await this.to(match, opts); await this.press(key); return s; }
}
