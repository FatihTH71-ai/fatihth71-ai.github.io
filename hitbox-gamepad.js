/**
 * Hitbox Gamepad Input Display
 *
 * Input sources (all merged into the same on-screen buttons):
 *  - Controllers through the browser Gamepad API. The browser/OS already talks to
 *    XInput, DirectInput and SDL for us, so this one code path covers all three:
 *      * "standard" mapping  -> XInput pads and SDL-recognised pads
 *      * any other mapping   -> DirectInput / generic HID pads (buttons, axes, hat)
 *    Per-controller remapping ("Learn") and SDL_GameControllerDB mapping strings
 *    are supported for pads that report the wrong layout.
 *  - Keyboard, with fully rebindable keys.
 *  - Rebindable hotkeys for overlay actions (settings, theme, logo, keyboard on/off).
 *
 * Everything is stored in localStorage and can be exported / imported as JSON.
 */
(() => {
	'use strict';

	/* ------------------------------------------------------------------ */
	/* Constants                                                          */
	/* ------------------------------------------------------------------ */

	const STORAGE_KEY = 'hitbox-overlay-config-v2';

	// On-screen slots. `id` matches the element id `b-<id>` in index.html and the
	// index of the button in the Gamepad API "standard" layout.
	const SLOTS = [
		{ id: 12, label: 'Up' },
		{ id: 13, label: 'Down' },
		{ id: 14, label: 'Left' },
		{ id: 15, label: 'Right' },
		{ id: 2, label: 'Top 1 (X)' },
		{ id: 3, label: 'Top 2 (Y)' },
		{ id: 5, label: 'Top 3 (RB)' },
		{ id: 4, label: 'Top 4 (LB)' },
		{ id: 0, label: 'Bottom 1 (A)' },
		{ id: 1, label: 'Bottom 2 (B)' },
		{ id: 7, label: 'Bottom 3 (RT)' },
		{ id: 6, label: 'Bottom 4 (LT)' },
	];
	const SLOT_IDS = new Set(SLOTS.map((s) => s.id));
	const DIR = { up: 12, down: 13, left: 14, right: 15 };

	// SDL_GameControllerDB names -> slot / standard button index
	const SDL_NAMES = {
		a: 0, b: 1, x: 2, y: 3,
		leftshoulder: 4, rightshoulder: 5, lefttrigger: 6, righttrigger: 7,
		back: 8, start: 9, leftstick: 10, rightstick: 11,
		dpup: 12, dpdown: 13, dpleft: 14, dpright: 15, guide: 16,
	};
	const SDL_HAT_MASK = { 1: 'up', 2: 'right', 4: 'down', 8: 'left' };

	// DirectInput hat switches show up as one axis: -1 (up) ... 1 (up-left) in
	// steps of 2/7, and > 1 when centred.
	const HAT_DIRS = [
		['up'], ['up', 'right'], ['right'], ['down', 'right'],
		['down'], ['down', 'left'], ['left'], ['up', 'left'],
	];
	const NO_DIRS = [];

	const ACTIONS = {
		toggleSettings: { label: 'Show / hide settings', run: () => toggleSettings() },
		toggleTheme: {
			label: 'Switch light / dark theme',
			run: () => { cfg.theme = cfg.theme === 'dark' ? 'light' : 'dark'; applyView(); save(); },
		},
		toggleLogo: {
			label: 'Switch logo orientation',
			run: () => { cfg.logo = cfg.logo === 'vertical' ? 'horizontal' : 'vertical'; applyView(); save(); },
		},
		toggleKeyboard: {
			label: 'Turn keyboard input on / off',
			run: () => {
				cfg.keyboardEnabled = !cfg.keyboardEnabled;
				state.keysDown.clear();
				save();
				setMessage(cfg.keyboardEnabled ? 'Keyboard input on.' : 'Keyboard input off.');
				renderSettings();
			},
		},
	};

	const DEFAULT_CONFIG = {
		theme: 'light',
		logo: 'vertical',
		keyboardEnabled: true,
		stickAsDpad: true,
		axisThreshold: 0.5,
		layoutScale: 'auto', // 'auto' fits the window, or a number (1 = original size)
		activePad: 'all',
		keys: {
			12: ['KeyW', 'ArrowUp'], 13: ['KeyS', 'ArrowDown'],
			14: ['KeyA', 'ArrowLeft'], 15: ['KeyD', 'ArrowRight'],
			2: ['KeyU'], 3: ['KeyI'], 5: ['KeyO'], 4: ['KeyP'],
			0: ['KeyJ'], 1: ['KeyK'], 7: ['KeyL'], 6: ['Semicolon'],
		},
		hotkeys: {
			toggleSettings: ['F2'],
			toggleTheme: ['F3'],
			toggleLogo: ['F4'],
			toggleKeyboard: ['F6'],
		},
		profiles: {}, // controller id -> { slots: {slotId: [input]}, stick: {x,y}, source }
	};

	/* ------------------------------------------------------------------ */
	/* State + config                                                     */
	/* ------------------------------------------------------------------ */

	const state = {
		pads: [],
		prev: {},         // pad index -> last frame snapshot (edge detection)
		rest: {},         // pad index -> axis values at first sight
		hatAxis: {},      // pad index -> detected hat axis index
		keysDown: new Set(),
		learn: null,      // { queue: [slotId], pos, armAt }
		capture: null,    // { type: 'slot'|'hotkey', ... }
		message: '',
		sdlOpen: false,
		sdlText: '',
		padSignature: '',
		statusText: '',
	};

	let cfg = clone(DEFAULT_CONFIG);
	let keyMap = new Map();     // KeyboardEvent.code -> [slotId]
	let hotkeyMap = new Map();  // combo string -> action name
	const autoCache = new Map();

	function clone(o) { return JSON.parse(JSON.stringify(o)); }

	function sanitizeInput(x) {
		if (!x || typeof x !== 'object') return null;
		if (x.t === 'b' && Number.isInteger(x.i) && x.i >= 0) return { t: 'b', i: x.i };
		if (x.t === 'a' && Number.isInteger(x.i) && x.i >= 0 && (x.s === 1 || x.s === -1)) {
			return { t: 'a', i: x.i, s: x.s, r: Number.isFinite(x.r) ? x.r : 0 };
		}
		if (x.t === 'hat' && typeof x.d === 'string' && x.d in DIR) {
			return Number.isInteger(x.i) && x.i >= 0 ? { t: 'hat', d: x.d, i: x.i } : { t: 'hat', d: x.d };
		}
		return null;
	}

	function sanitizeProfile(p) {
		if (!p || typeof p !== 'object' || !p.slots || typeof p.slots !== 'object') return null;
		const slots = {};
		for (const [id, list] of Object.entries(p.slots)) {
			if (!SLOT_IDS.has(+id) || !Array.isArray(list)) continue;
			slots[id] = list.map(sanitizeInput).filter(Boolean);
		}
		const sx = p.stick && Number.isInteger(p.stick.x) ? p.stick.x : 0;
		const sy = p.stick && Number.isInteger(p.stick.y) ? p.stick.y : 1;
		return { slots, stick: { x: sx, y: sy }, source: p.source === 'sdl' ? 'sdl' : 'learned' };
	}

	function mergeConfig(target, s) {
		if (!s || typeof s !== 'object') return target;
		if (s.theme === 'dark' || s.theme === 'light') target.theme = s.theme;
		if (s.logo === 'vertical' || s.logo === 'horizontal') target.logo = s.logo;
		if (typeof s.keyboardEnabled === 'boolean') target.keyboardEnabled = s.keyboardEnabled;
		if (typeof s.stickAsDpad === 'boolean') target.stickAsDpad = s.stickAsDpad;
		if (Number.isFinite(s.axisThreshold)) target.axisThreshold = Math.min(0.95, Math.max(0.1, s.axisThreshold));
		if (s.layoutScale === 'auto' || (Number.isFinite(s.layoutScale) && s.layoutScale >= 0.4 && s.layoutScale <= 5)) {
			target.layoutScale = s.layoutScale;
		}
		if (s.activePad === 'all' || Number.isInteger(s.activePad)) target.activePad = s.activePad;
		const strings = (a) => Array.isArray(a) ? a.filter((v) => typeof v === 'string' && v) : null;
		if (s.keys && typeof s.keys === 'object') {
			for (const { id } of SLOTS) {
				const list = strings(s.keys[id]);
				if (list) target.keys[id] = list;
			}
		}
		if (s.hotkeys && typeof s.hotkeys === 'object') {
			for (const name of Object.keys(ACTIONS)) {
				const list = strings(s.hotkeys[name]);
				if (list) target.hotkeys[name] = list;
			}
		}
		if (s.profiles && typeof s.profiles === 'object') {
			for (const [id, p] of Object.entries(s.profiles)) {
				const clean = sanitizeProfile(p);
				if (clean) target.profiles[id] = clean;
			}
		}
		return target;
	}

	function load() {
		const fresh = clone(DEFAULT_CONFIG);
		try {
			const raw = localStorage.getItem(STORAGE_KEY);
			if (raw) mergeConfig(fresh, JSON.parse(raw));
		} catch (e) { /* storage unavailable or corrupted: fall back to defaults */ }
		return fresh;
	}

	function save() {
		try { localStorage.setItem(STORAGE_KEY, JSON.stringify(cfg)); } catch (e) { /* ignore */ }
	}

	function rebuildKeyMaps() {
		keyMap = new Map();
		for (const { id } of SLOTS) {
			for (const code of cfg.keys[id] || []) {
				if (!keyMap.has(code)) keyMap.set(code, []);
				keyMap.get(code).push(id);
			}
		}
		hotkeyMap = new Map();
		for (const [name, combos] of Object.entries(cfg.hotkeys)) {
			for (const combo of combos) hotkeyMap.set(combo, name);
		}
	}

	/* ------------------------------------------------------------------ */
	/* DOM helpers                                                        */
	/* ------------------------------------------------------------------ */

	const body = document.body;
	const gamepadInfo = document.getElementById('gamepad-info');
	const connectedMarks = document.querySelectorAll('.is-connected');
	const elements = new Map(SLOTS.map(({ id }) => [id, document.getElementById(`b-${id}`)]));

	function h(tag, props = {}, ...kids) {
		const el = document.createElement(tag);
		for (const [k, v] of Object.entries(props)) {
			if (k === 'class') el.className = v;
			else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
			else if (v === true) el.setAttribute(k, '');
			else if (v !== false && v != null) el.setAttribute(k, v);
		}
		for (const kid of kids.flat()) if (kid != null && kid !== false) el.append(kid);
		return el;
	}

	function btn(label, onclick, disabled = false, title = '') {
		return h('button', { type: 'button', onclick, disabled, title }, label);
	}

	function setMessage(text) {
		state.message = text;
		const el = document.getElementById('settings-status');
		if (el) el.textContent = text;
	}

	/* ------------------------------------------------------------------ */
	/* Controllers: profiles + evaluation                                 */
	/* ------------------------------------------------------------------ */

	function deviceKind(gp) {
		if (/xinput/i.test(gp.id)) return 'XInput';
		if (gp.mapping === 'standard') return 'SDL / standard';
		return 'DirectInput / generic';
	}

	// Default layout when the user has not remapped a controller.
	function autoProfile(gp) {
		const key = `${gp.id}|${gp.mapping}`;
		if (autoCache.has(key)) return autoCache.get(key);
		const slots = {};
		for (const { id } of SLOTS) slots[id] = [{ t: 'b', i: id }];
		if (gp.mapping !== 'standard') {
			// Generic pads: also accept the hat switch for the directions.
			for (const [name, id] of Object.entries(DIR)) slots[id].push({ t: 'hat', d: name });
		}
		const profile = { slots, stick: { x: 0, y: 1 }, source: 'auto' };
		autoCache.set(key, profile);
		return profile;
	}

	function profileFor(gp) {
		return cfg.profiles[gp.id] || autoProfile(gp);
	}

	function decodeHat(v) {
		if (typeof v !== 'number' || v > 1.1 || v < -1.1) return NO_DIRS;
		return HAT_DIRS[Math.round((v + 1) * 3.5)] || NO_DIRS;
	}

	function hatAxisFor(gp) {
		if (gp.index in state.hatAxis) return state.hatAxis[gp.index];
		for (let i = 0; i < gp.axes.length; i++) {
			if (gp.axes[i] > 1.1) { state.hatAxis[gp.index] = i; return i; }
		}
		return -1; // not seen centred yet: ignore rather than guess
	}

	function evalInput(inp, gp) {
		switch (inp.t) {
			case 'b': {
				const b = gp.buttons[inp.i];
				return !!b && (b.pressed || b.value > 0.5);
			}
			case 'a': {
				const v = gp.axes[inp.i];
				return typeof v === 'number' && (v - (inp.r || 0)) * inp.s > cfg.axisThreshold;
			}
			case 'hat': {
				const axis = inp.i !== undefined ? inp.i : hatAxisFor(gp);
				if (axis < 0) return false;
				return decodeHat(gp.axes[axis]).includes(inp.d);
			}
			default: return false;
		}
	}

	function evaluatePad(gp, out) {
		const profile = profileFor(gp);
		for (const [id, inputs] of Object.entries(profile.slots)) {
			if (inputs.some((inp) => evalInput(inp, gp))) out.add(+id);
		}
		if (cfg.stickAsDpad && profile.stick) {
			const x = gp.axes[profile.stick.x];
			const y = gp.axes[profile.stick.y];
			const th = cfg.axisThreshold;
			if (x < -th) out.add(DIR.left);
			if (x > th) out.add(DIR.right);
			if (y < -th) out.add(DIR.up);
			if (y > th) out.add(DIR.down);
		}
	}

	function readPads() {
		const list = navigator.getGamepads ? navigator.getGamepads() : [];
		return Array.from(list || []).filter((gp) => gp && gp.connected);
	}

	// The pad shown in the settings panel (selected one, else the first connected).
	function uiPad() {
		if (Number.isInteger(cfg.activePad)) {
			const hit = state.pads.find((p) => p.index === cfg.activePad);
			if (hit) return hit;
		}
		return state.pads[0] || null;
	}

	/* ------------------------------------------------------------------ */
	/* SDL_GameControllerDB mapping strings                               */
	/* ------------------------------------------------------------------ */

	// e.g. "030000005e040000,Xbox Controller,a:b0,b:b1,...,dpup:h0.1,leftx:a0,lefty:a1,platform:Windows,"
	// Only one hat is exposed by browsers, so the hat number is ignored.
	function parseSDL(text) {
		const slots = {};
		const stick = { x: null, y: null };
		let found = 0;
		for (const raw of text.split(',')) {
			const part = raw.trim();
			const colon = part.indexOf(':');
			if (colon < 1) continue;
			const key = part.slice(0, colon);
			const val = part.slice(colon + 1);
			if (key === 'leftx' || key === 'lefty') {
				const m = /^[+-]?a(\d+)~?$/.exec(val);
				if (m) { stick[key === 'leftx' ? 'x' : 'y'] = +m[1]; found++; }
				continue;
			}
			if (!(key in SDL_NAMES) || !SLOT_IDS.has(SDL_NAMES[key])) continue;
			const m = /^([+-]?)(a|b|h)(\d+)(?:\.(\d+))?(~?)$/.exec(val);
			if (!m) continue;
			const [, sign, kind, n, mask, invert] = m;
			let input;
			if (kind === 'b') {
				input = { t: 'b', i: +n };
			} else if (kind === 'a') {
				let s = sign === '-' ? -1 : 1;
				if (invert) s = -s;
				input = { t: 'a', i: +n, s, r: 0 };
			} else {
				const d = SDL_HAT_MASK[mask];
				if (!d) continue;
				input = { t: 'hat', d };
			}
			const id = SDL_NAMES[key];
			(slots[id] = slots[id] || []).push(input);
			found++;
		}
		if (!found) return null;
		const hasStick = stick.x !== null && stick.y !== null;
		return { slots, stick: hasStick ? stick : { x: 0, y: 1 }, source: 'sdl' };
	}

	/* ------------------------------------------------------------------ */
	/* Learn mode (controller remapping)                                  */
	/* ------------------------------------------------------------------ */

	function snapshot(gp) {
		const rest = state.rest[gp.index] || (state.rest[gp.index] = Array.from(gp.axes));
		const buttons = Array.from(gp.buttons, (b) => b.pressed || b.value > 0.5);
		const dev = Array.from(gp.axes, (v, i) => {
			if (rest[i] > 1.1) { // hat axis
				const dirs = decodeHat(v);
				return dirs.length === 1 ? dirs[0] : null;
			}
			const delta = v - rest[i];
			return Math.abs(delta) > 0.6 ? Math.sign(delta) : null;
		});
		return { buttons, dev };
	}

	function detectNewInput(gp, prev, cur) {
		for (let i = 0; i < cur.buttons.length; i++) {
			if (cur.buttons[i] && !prev.buttons[i]) return { t: 'b', i };
		}
		const rest = state.rest[gp.index];
		for (let i = 0; i < cur.dev.length; i++) {
			if (cur.dev[i] === null || cur.dev[i] === prev.dev[i]) continue;
			if (typeof cur.dev[i] === 'string') return { t: 'hat', d: cur.dev[i], i };
			return { t: 'a', i, s: cur.dev[i], r: rest[i] };
		}
		return null;
	}

	function sameInput(a, b) {
		return a.t === b.t && a.i === b.i && a.s === b.s && a.d === b.d;
	}

	function commitBinding(gp, slotId, input) {
		let profile = cfg.profiles[gp.id];
		if (!profile) {
			profile = clone(autoProfile(gp));
			profile.source = 'learned';
			cfg.profiles[gp.id] = profile;
		}
		// An input can only drive one slot.
		for (const list of Object.values(profile.slots)) {
			for (let i = list.length - 1; i >= 0; i--) if (sameInput(list[i], input)) list.splice(i, 1);
		}
		profile.slots[slotId] = [input];
		save();
	}

	function startLearn(queue) {
		if (!state.pads.length) {
			setMessage('No controller detected. Press a button on the controller first.');
			return;
		}
		state.capture = null;
		state.learn = { queue, pos: 0, armAt: performance.now() + 300 };
		announceLearn();
		renderSettings();
	}

	function announceLearn() {
		const l = state.learn;
		if (!l) return;
		const slot = SLOTS.find((s) => s.id === l.queue[l.pos]);
		setMessage(`Press the controller input for "${slot.label}" (${l.pos + 1}/${l.queue.length}).`);
	}

	function advanceLearn() {
		const l = state.learn;
		l.pos++;
		l.armAt = performance.now() + 350;
		if (l.pos >= l.queue.length) {
			state.learn = null;
			setMessage('Controller mapping saved.');
		} else {
			announceLearn();
		}
		renderSettings();
	}

	function cancelLearn(message = 'Learning cancelled.') {
		if (!state.learn) return;
		state.learn = null;
		setMessage(message);
		renderSettings();
	}

	/* ------------------------------------------------------------------ */
	/* Keyboard                                                           */
	/* ------------------------------------------------------------------ */

	const MOD_CODES = new Set([
		'ControlLeft', 'ControlRight', 'ShiftLeft', 'ShiftRight',
		'AltLeft', 'AltRight', 'MetaLeft', 'MetaRight',
	]);
	const KEY_LABELS = {
		ArrowUp: '↑', ArrowDown: '↓', ArrowLeft: '←', ArrowRight: '→',
		Semicolon: ';', Comma: ',', Period: '.', Slash: '/', Backslash: '\\',
		Quote: "'", BracketLeft: '[', BracketRight: ']', Minus: '-', Equal: '=',
		Backquote: '`', Escape: 'Esc',
	};

	function prettyKey(code) {
		if (KEY_LABELS[code]) return KEY_LABELS[code];
		if (/^Key[A-Z]$/.test(code)) return code.slice(3);
		if (/^Digit\d$/.test(code)) return code.slice(5);
		if (code.startsWith('Numpad')) return `Num ${code.slice(6)}`;
		return code.replace(/(Left|Right)$/, ' $1');
	}

	function prettyCombo(combo) {
		const parts = combo.split('+');
		const key = parts.pop();
		return [...parts, prettyKey(key)].join(' + ');
	}

	function comboOf(e) {
		return (e.ctrlKey ? 'Ctrl+' : '') + (e.altKey ? 'Alt+' : '') +
			(e.shiftKey ? 'Shift+' : '') + (e.metaKey ? 'Meta+' : '') + e.code;
	}

	function removeKeyEverywhere(code) {
		let movedFrom = null;
		for (const { id, label } of SLOTS) {
			const list = cfg.keys[id];
			const at = list.indexOf(code);
			if (at !== -1) { list.splice(at, 1); movedFrom = label; }
		}
		for (const [name, list] of Object.entries(cfg.hotkeys)) {
			const at = list.indexOf(code);
			if (at !== -1) { list.splice(at, 1); movedFrom = ACTIONS[name].label; }
		}
		return movedFrom;
	}

	function removeComboEverywhere(combo) {
		let movedFrom = null;
		for (const [name, list] of Object.entries(cfg.hotkeys)) {
			const at = list.indexOf(combo);
			if (at !== -1) { list.splice(at, 1); movedFrom = ACTIONS[name].label; }
		}
		// A plain (no modifier) hotkey also shadows a button key with the same code.
		if (!combo.includes('+')) {
			for (const { id, label } of SLOTS) {
				const list = cfg.keys[id];
				const at = list.indexOf(combo);
				if (at !== -1) { list.splice(at, 1); movedFrom = label; }
			}
		}
		return movedFrom;
	}

	function beginCapture(capture) {
		state.learn = null;
		state.capture = capture;
		if (capture.type === 'slot') {
			const slot = SLOTS.find((s) => s.id === capture.slotId);
			setMessage(`Press the key for "${slot.label}". Esc cancels.`);
		} else {
			setMessage(`Press the shortcut for "${ACTIONS[capture.action].label}". Esc cancels.`);
		}
		renderSettings();
	}

	function endCapture(message) {
		state.capture = null;
		setMessage(message);
		rebuildKeyMaps();
		save();
		renderSettings();
	}

	function handleCapture(e) {
		e.preventDefault();
		const cap = state.capture;
		if (e.code === 'Escape') { endCapture('Cancelled.'); return; }
		if (cap.type === 'slot') {
			const moved = removeKeyEverywhere(e.code);
			const list = cfg.keys[cap.slotId];
			if (cap.mode === 'set') cfg.keys[cap.slotId] = [e.code];
			else if (list.length < 3) list.push(e.code);
			const note = moved ? ` (taken from ${moved})` : '';
			endCapture(`Bound ${prettyKey(e.code)}${note}.`);
		} else {
			if (MOD_CODES.has(e.code)) return; // wait for the real key
			const combo = comboOf(e);
			const moved = removeComboEverywhere(combo);
			cfg.hotkeys[cap.action] = [combo];
			const note = moved ? ` (taken from ${moved})` : '';
			endCapture(`Shortcut set to ${prettyCombo(combo)}${note}.`);
		}
	}

	function onKeyDown(e) {
		if (state.capture) { handleCapture(e); return; }
		if (state.learn && e.code === 'Escape') { cancelLearn(); return; }
		const t = e.target;
		const typing = t && (t.tagName === 'TEXTAREA' || (t.tagName === 'INPUT' && t.type === 'text'));
		if (typing) return;
		const inUi = !!(t && t.closest && t.closest('#settings'));

		const action = hotkeyMap.get(comboOf(e));
		if (action) {
			if (!e.repeat) ACTIONS[action].run();
			e.preventDefault();
			return;
		}
		if (cfg.keyboardEnabled && keyMap.has(e.code)) {
			state.keysDown.add(e.code);
			if (!inUi) e.preventDefault(); // stop arrows / space from scrolling
		}
	}

	function onKeyUp(e) {
		state.keysDown.delete(e.code);
	}

	/* ------------------------------------------------------------------ */
	/* Frame loop                                                         */
	/* ------------------------------------------------------------------ */

	function render(pressed) {
		for (const [id, el] of elements) {
			if (el) el.classList.toggle('pressed', pressed.has(id));
		}
	}

	function updateStatus() {
		const n = state.pads.length;
		let text;
		if (n) text = n === 1 ? 'Connected' : `${n} controllers connected`;
		else text = cfg.keyboardEnabled ? 'Keyboard only' : 'Not Connected';
		if (text !== state.statusText) {
			state.statusText = text;
			if (gamepadInfo) gamepadInfo.textContent = text;
			connectedMarks.forEach((m) => m.classList.toggle('connected', n > 0));
		}
	}

	function frame() {
		const pads = readPads();
		state.pads = pads;

		const signature = pads.map((p) => `${p.index}:${p.id}:${p.mapping}`).join('|');
		const padsChanged = signature !== state.padSignature;
		state.padSignature = signature;

		const pressed = new Set();
		let learnHit = null;

		for (const gp of pads) {
			const cur = snapshot(gp);
			const prev = state.prev[gp.index];
			if (state.learn && prev && !learnHit && performance.now() >= state.learn.armAt) {
				const input = detectNewInput(gp, prev, cur);
				if (input) learnHit = { gp, input };
			}
			state.prev[gp.index] = cur;
			if (cfg.activePad === 'all' || cfg.activePad === gp.index) evaluatePad(gp, pressed);
		}

		if (learnHit) {
			commitBinding(learnHit.gp, state.learn.queue[state.learn.pos], learnHit.input);
			advanceLearn();
		}

		if (cfg.keyboardEnabled) {
			for (const code of state.keysDown) {
				for (const id of keyMap.get(code) || []) pressed.add(id);
			}
		}

		render(pressed);
		updateStatus();
		if (padsChanged) renderSettings();
		requestAnimationFrame(frame);
	}

	/* ------------------------------------------------------------------ */
	/* View (theme / logo / settings visibility)                          */
	/* ------------------------------------------------------------------ */

	function applyView() {
		body.classList.toggle('dark', cfg.theme === 'dark');
		document.querySelectorAll('.hitbox-logo').forEach((logo) => {
			logo.classList.toggle('vertical', cfg.logo === 'vertical');
		});
		const theme = document.getElementById('theme-select');
		const logo = document.getElementById('logo-select');
		if (theme) theme.value = cfg.theme;
		if (logo) logo.value = cfg.logo;
		applyLayout();
	}

	// The layout is drawn in vmin units, which leaves it small on wide windows.
	// Scale it so it fills the window width (and at most ~70% of the height),
	// or use the manual size from the settings.
	const LAYOUT_W = 92; // layout width in vmin
	const LAYOUT_H = 44; // layout height in vmin
	function applyLayout() {
		const vmin = Math.min(window.innerWidth, window.innerHeight) / 100;
		let scale = cfg.layoutScale;
		if (scale === 'auto') {
			scale = Math.min(
				(window.innerWidth - 16) / (LAYOUT_W * vmin),
				(window.innerHeight * 0.7) / (LAYOUT_H * vmin));
		}
		scale = Math.min(5, Math.max(0.4, scale));
		body.style.setProperty('--layout-scale', scale.toFixed(3));
	}

	function toggleSettings(force) {
		const panel = document.getElementById('settings');
		if (!panel) return;
		panel.hidden = typeof force === 'boolean' ? !force : !panel.hidden;
		const opener = document.getElementById('settings-toggle');
		if (opener) opener.setAttribute('aria-expanded', String(!panel.hidden));
		if (!panel.hidden) renderSettings();
	}

	/* ------------------------------------------------------------------ */
	/* Settings panel                                                     */
	/* ------------------------------------------------------------------ */

	function bindingLabel(profile, slotId) {
		const list = (profile && profile.slots[slotId]) || [];
		if (!list.length) return 'None';
		return list.map((inp) => {
			if (inp.t === 'b') return `Button ${inp.i}`;
			if (inp.t === 'a') return `Axis ${inp.i} ${inp.s > 0 ? '+' : '−'}`;
			return `Hat ${inp.d}`;
		}).join(' / ');
	}

	function controllersSection(target) {
		const options = [h('option', { value: 'all' }, 'All controllers')];
		for (const gp of state.pads) {
			options.push(h('option', { value: String(gp.index) }, `#${gp.index} ${gp.id}`));
		}
		const select = h('select', {
			id: 'pad-select',
			onchange: (e) => {
				cfg.activePad = e.target.value === 'all' ? 'all' : +e.target.value;
				save();
				renderSettings();
			},
		}, options);
		select.value = String(cfg.activePad);
		if (select.value !== String(cfg.activePad)) select.value = 'all';

		const profile = target ? profileFor(target) : null;
		const info = target
			? h('p', { class: 'muted' },
				`${deviceKind(target)}, ${target.buttons.length} buttons, ${target.axes.length} axes. ` +
				`Mapping: ${profile.source === 'auto' ? 'automatic' : profile.source === 'sdl' ? 'SDL string' : 'learned'}.`)
			: h('p', { class: 'muted' }, 'No controller found. Press any button on it so the browser reports it.');

		const learning = !!state.learn;
		const actions = h('div', { class: 'row-actions wrap' },
			btn('Remap all', () => startLearn(SLOTS.map((s) => s.id)), !target || learning),
			btn('Reset to automatic', () => {
				delete cfg.profiles[target.id];
				save();
				setMessage('Controller mapping reset.');
				renderSettings();
			}, !target || !cfg.profiles[target && target.id]),
			btn('Import SDL mapping', () => { state.sdlOpen = !state.sdlOpen; renderSettings(); }, !target),
			learning ? btn('Skip', () => advanceLearn()) : null,
			learning ? btn('Cancel', () => cancelLearn()) : null,
		);

		const sdl = state.sdlOpen && target ? h('div', { class: 'sdl' },
			h('label', { for: 'sdl-text' }, 'Paste one line from SDL_GameControllerDB (gamecontrollerdb.txt)'),
			h('textarea', {
				id: 'sdl-text', rows: 4, spellcheck: 'false',
				oninput: (e) => { state.sdlText = e.target.value; },
			}, state.sdlText),
			btn('Apply to this controller', () => {
				const parsed = parseSDL(state.sdlText);
				if (!parsed) { setMessage('No usable SDL mapping found in that text.'); return; }
				cfg.profiles[target.id] = parsed;
				state.sdlOpen = false;
				state.sdlText = '';
				save();
				setMessage('SDL mapping applied.');
				renderSettings();
			}),
		) : null;

		return h('section', {},
			h('h3', {}, 'Controller'),
			h('label', { for: 'pad-select' }, 'Use input from'),
			select, info, actions, sdl);
	}

	function bindingsSection(target) {
		const profile = target ? profileFor(target) : null;
		const rows = SLOTS.map(({ id, label }) => {
			const keys = cfg.keys[id] || [];
			const capturing = state.capture && state.capture.type === 'slot' && state.capture.slotId === id;
			const learning = state.learn && state.learn.queue[state.learn.pos] === id;
			return h('tr', {},
				h('th', { scope: 'row' }, label),
				h('td', {},
					capturing ? h('em', {}, 'Press a key…')
						: keys.length ? keys.map((k) => h('kbd', {}, prettyKey(k)))
							: h('span', { class: 'muted' }, 'None'),
					h('span', { class: 'row-actions' },
						btn('Set', () => beginCapture({ type: 'slot', slotId: id, mode: 'set' })),
						btn('Add', () => beginCapture({ type: 'slot', slotId: id, mode: 'add' }), keys.length >= 3),
						btn('Clear', () => { cfg.keys[id] = []; rebuildKeyMaps(); save(); renderSettings(); }, !keys.length))),
				h('td', {},
					learning ? h('em', {}, 'Press a control…') : h('span', {}, bindingLabel(profile, id)),
					h('span', { class: 'row-actions' },
						btn('Learn', () => startLearn([id]), !target || !!state.learn))));
		});
		return h('section', {},
			h('h3', {}, 'Buttons'),
			h('div', { class: 'table-wrap' },
				h('table', {},
					h('thead', {}, h('tr', {}, h('th', {}, 'Button'), h('th', {}, 'Keyboard'), h('th', {}, 'Controller'))),
					h('tbody', {}, rows))));
	}

	function hotkeysSection() {
		const rows = Object.entries(ACTIONS).map(([name, action]) => {
			const combos = cfg.hotkeys[name] || [];
			const capturing = state.capture && state.capture.type === 'hotkey' && state.capture.action === name;
			return h('tr', {},
				h('th', { scope: 'row' }, action.label),
				h('td', {},
					capturing ? h('em', {}, 'Press a shortcut…')
						: combos.length ? combos.map((c) => h('kbd', {}, prettyCombo(c)))
							: h('span', { class: 'muted' }, 'None'),
					h('span', { class: 'row-actions' },
						btn('Set', () => beginCapture({ type: 'hotkey', action: name })),
						btn('Reset', () => {
							removeComboEverywhere(DEFAULT_CONFIG.hotkeys[name][0]);
							cfg.hotkeys[name] = [...DEFAULT_CONFIG.hotkeys[name]];
							rebuildKeyMaps(); save(); renderSettings();
						}),
						btn('Clear', () => { cfg.hotkeys[name] = []; rebuildKeyMaps(); save(); renderSettings(); }, !combos.length))));
		});
		return h('section', {},
			h('h3', {}, 'Hotkeys'),
			h('div', { class: 'table-wrap' }, h('table', {}, h('tbody', {}, rows))));
	}

	function optionsSection() {
		const fileInput = h('input', {
			type: 'file', accept: 'application/json', hidden: true, id: 'import-file',
			onchange: (e) => {
				const file = e.target.files[0];
				if (!file) return;
				file.text().then((text) => {
					const fresh = clone(DEFAULT_CONFIG);
					mergeConfig(fresh, JSON.parse(text));
					cfg = fresh;
					autoCache.clear();
					rebuildKeyMaps(); applyView(); save();
					setMessage('Settings imported.');
					renderSettings();
				}).catch(() => setMessage('That file is not a valid settings export.'));
				e.target.value = '';
			},
		});
		const threshold = h('input', {
			type: 'range', id: 'axis-threshold', min: '0.1', max: '0.95', step: '0.05',
			value: String(cfg.axisThreshold),
			oninput: (e) => {
				cfg.axisThreshold = +e.target.value;
				document.getElementById('axis-threshold-value').textContent = cfg.axisThreshold.toFixed(2);
				save();
			},
		});
		const auto = cfg.layoutScale === 'auto';
		const sizeValue = h('span', { id: 'layout-scale-value' },
			auto ? 'auto' : `${Math.round(cfg.layoutScale * 100)}%`);
		const sizeSlider = h('input', {
			type: 'range', id: 'layout-scale', min: '0.5', max: '3', step: '0.05',
			value: String(auto ? 1 : cfg.layoutScale), disabled: auto,
			oninput: (e) => {
				cfg.layoutScale = +e.target.value;
				sizeValue.textContent = `${Math.round(cfg.layoutScale * 100)}%`;
				applyLayout();
				save();
			},
		});
		return h('section', {},
			h('h3', {}, 'Options'),
			h('label', { class: 'check' },
				h('input', {
					type: 'checkbox', checked: auto,
					onchange: (e) => {
						cfg.layoutScale = e.target.checked ? 'auto' : 1;
						applyLayout(); save(); renderSettings();
					},
				}), 'Fit layout to window'),
			h('label', { for: 'layout-scale' }, 'Layout size ', sizeValue),
			sizeSlider,
			h('label', { class: 'check' },
				h('input', {
					type: 'checkbox', checked: cfg.keyboardEnabled,
					onchange: (e) => { cfg.keyboardEnabled = e.target.checked; state.keysDown.clear(); save(); },
				}), 'Keyboard input'),
			h('label', { class: 'check' },
				h('input', {
					type: 'checkbox', checked: cfg.stickAsDpad,
					onchange: (e) => { cfg.stickAsDpad = e.target.checked; save(); },
				}), 'Left stick also drives the directions'),
			h('label', { for: 'axis-threshold' }, 'Stick / axis threshold ',
				h('span', { id: 'axis-threshold-value' }, cfg.axisThreshold.toFixed(2))),
			threshold,
			h('div', { class: 'row-actions wrap' },
				btn('Export settings', exportConfig),
				btn('Import settings', () => fileInput.click()),
				btn('Reset everything', () => {
					if (!window.confirm('Reset all keys, hotkeys and controller mappings?')) return;
					cfg = clone(DEFAULT_CONFIG);
					autoCache.clear();
					rebuildKeyMaps(); applyView(); save();
					setMessage('All settings reset.');
					renderSettings();
				}),
				fileInput));
	}

	function exportConfig() {
		const blob = new Blob([JSON.stringify(cfg, null, 2)], { type: 'application/json' });
		const url = URL.createObjectURL(blob);
		const a = h('a', { href: url, download: 'hitbox-overlay-settings.json' });
		document.body.append(a);
		a.click();
		a.remove();
		setTimeout(() => URL.revokeObjectURL(url), 1000);
	}

	function renderSettings() {
		const root = document.getElementById('settings');
		if (!root || root.hidden) return;
		const target = uiPad();
		root.replaceChildren(
			h('div', { class: 'settings-head' },
				h('h2', {}, 'Input settings'),
				btn('Close', () => toggleSettings(false))),
			h('p', { id: 'settings-status', class: 'status', role: 'status', 'aria-live': 'polite' }, state.message),
			controllersSection(target),
			bindingsSection(target),
			hotkeysSection(),
			optionsSection());
	}

	/* ------------------------------------------------------------------ */
	/* Boot                                                               */
	/* ------------------------------------------------------------------ */

	function init() {
		cfg = load();
		rebuildKeyMaps();

		if (new URLSearchParams(location.search).has('clean')) body.classList.add('clean');

		const theme = document.getElementById('theme-select');
		const logo = document.getElementById('logo-select');
		if (theme) theme.addEventListener('change', (e) => { cfg.theme = e.target.value; applyView(); save(); });
		if (logo) logo.addEventListener('change', (e) => { cfg.logo = e.target.value; applyView(); save(); });
		const opener = document.getElementById('settings-toggle');
		if (opener) opener.addEventListener('click', () => toggleSettings());

		window.addEventListener('keydown', onKeyDown);
		window.addEventListener('keyup', onKeyUp);
		window.addEventListener('blur', () => state.keysDown.clear());
		window.addEventListener('resize', applyLayout);
		window.addEventListener('gamepadconnected', () => renderSettings());
		window.addEventListener('gamepaddisconnected', (e) => {
			const i = e.gamepad.index;
			delete state.prev[i];
			delete state.rest[i];
			delete state.hatAxis[i];
			if (state.learn) cancelLearn('Controller disconnected. Learning cancelled.');
			renderSettings();
		});

		applyView();
		requestAnimationFrame(frame);
	}

	init();
})();
