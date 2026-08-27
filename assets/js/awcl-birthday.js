/**
 * Replace Amelia’s month-grid datepicker with a native date input on the
 * step / catalog booking Info step (#am-cf-{id}).
 *
 * Amelia’s production Vue build does not expose __vueParentComponent on field
 * nodes. Write YYYY-MM-DD into Vuex the same way the Info step does:
 * booking.appointment.bookings[0].customFields[id].value = local Date.
 *
 * @package Amelia_WC_Customer_Link
 */
(function () {
	'use strict';

	function getConfig() {
		return window.awclBirthday || {};
	}

	function getCfId() {
		return parseInt(getConfig().cfId, 10) || 0;
	}

	function pad2(n) {
		var s = String(n);
		return s.length < 2 ? '0' + s : s;
	}

	function toYmd(value) {
		if (!value) {
			return '';
		}
		if (typeof value === 'string') {
			var match = value.match(/(\d{4}-\d{2}-\d{2})/);
			return match ? match[1] : '';
		}
		if (Object.prototype.toString.call(value) === '[object Date]' && !isNaN(value.getTime())) {
			return value.getFullYear() + '-' + pad2(value.getMonth() + 1) + '-' + pad2(value.getDate());
		}
		return '';
	}

	function ymdToLocalDate(ymd) {
		var parts = ymd.split('-');
		if (parts.length !== 3) {
			return null;
		}
		var y = parseInt(parts[0], 10);
		var m = parseInt(parts[1], 10);
		var d = parseInt(parts[2], 10);
		if (!y || !m || !d) {
			return null;
		}
		return new Date(y, m - 1, d);
	}

	function getVueApp(fromEl) {
		var el = fromEl;
		while (el && el !== document.documentElement && el !== document.body) {
			if (el.__vue_app__) {
				return el.__vue_app__;
			}
			el = el.parentElement;
		}

		var roots = document.querySelectorAll(
			'[id^="amelia-v2-booking-"], .amelia-v2-booking, .amelia-app'
		);
		for (var i = 0; i < roots.length; i++) {
			if (roots[i].__vue_app__) {
				return roots[i].__vue_app__;
			}
		}

		return null;
	}

	function getStore(fromEl) {
		var app = getVueApp(fromEl);
		if (!app) {
			return null;
		}

		var gp =
			(app.config && app.config.globalProperties) ||
			(app._context && app._context.config && app._context.config.globalProperties);
		if (gp && gp.$store) {
			return gp.$store;
		}

		var provides = app._context && app._context.provides;
		if (provides && provides.store) {
			return provides.store;
		}

		return null;
	}

	function getCfEntry(store, cfId) {
		if (!store || !store.state) {
			return null;
		}

		try {
			var bookings = store.state.booking.appointment.bookings;
			var fields = bookings && bookings[0] && bookings[0].customFields;
			if (!fields) {
				return null;
			}
			return fields[cfId] || fields[String(cfId)] || null;
		} catch (e) {
			return null;
		}
	}

	function findOnSelectedDate(wrapper) {
		var els = [wrapper].concat(Array.prototype.slice.call(wrapper.querySelectorAll('*')));
		for (var i = 0; i < els.length; i++) {
			var inst = els[i].__vueParentComponent;
			var hops = 0;
			while (inst && hops < 25) {
				var props = inst.vnode && inst.vnode.props;
				if (props && typeof props.onSelectedDate === 'function') {
					return props.onSelectedDate;
				}
				inst = inst.parent;
				hops += 1;
			}
		}
		return null;
	}

	function writeBirthday(wrapper, ymd) {
		var cfId = getCfId();
		var onSelectedDate = findOnSelectedDate(wrapper);
		if (onSelectedDate) {
			if (!ymd) {
				return true;
			}
			onSelectedDate(ymd);
			return true;
		}

		var store = getStore(wrapper);
		var entry = getCfEntry(store, cfId);
		if (!entry) {
			return false;
		}

		if (!ymd) {
			entry.value = '';
			return true;
		}

		var localDate = ymdToLocalDate(ymd);
		if (!localDate) {
			return false;
		}

		entry.value = localDate;
		return true;
	}

	function closeTeleportedCalendars() {
		var nodes = document.querySelectorAll('.am-popover-calendar');
		for (var i = 0; i < nodes.length; i++) {
			var el = nodes[i];
			var popper = el.classList.contains('el-popper') ? el : el.closest('.el-popper') || el;
			popper.style.display = 'none';
		}
	}

	function enhance(wrapper) {
		if (!wrapper || wrapper.querySelector('.awcl-birthday-input')) {
			return;
		}

		if (!wrapper.querySelector('.am-dp, .am-dp__input')) {
			return;
		}

		var cfg = getConfig();
		wrapper.classList.add('awcl-birthday-native');

		var input = document.createElement('input');
		input.type = 'date';
		input.className = 'awcl-birthday-input';
		input.autocomplete = 'bday';
		if (cfg.min) {
			input.min = cfg.min;
		}
		if (cfg.max) {
			input.max = cfg.max;
		}

		var label = wrapper.querySelector('.el-form-item__label, .am-ff__item-label');
		if (label && label.textContent) {
			input.setAttribute('aria-label', label.textContent.trim());
		}

		var store = getStore(wrapper);
		var entry = getCfEntry(store, getCfId());
		var existing = entry ? toYmd(entry.value) : '';
		if (existing) {
			input.value = existing;
		}

		function sync() {
			writeBirthday(wrapper, input.value);
		}

		input.addEventListener('change', sync);
		input.addEventListener('input', sync);

		wrapper.addEventListener(
			'click',
			function (e) {
				if (e.target && e.target.closest && e.target.closest('.awcl-birthday-input')) {
					return;
				}
				if (e.target && e.target.closest && e.target.closest('.am-dp, .am-dp__input, .am-dp__wrapper')) {
					e.stopPropagation();
					e.preventDefault();
				}
			},
			true
		);

		var content = wrapper.querySelector('.el-form-item__content') || wrapper;
		content.appendChild(input);
		closeTeleportedCalendars();
	}

	function scan() {
		var cfId = getCfId();
		if (!cfId) {
			return;
		}

		var nodes = document.querySelectorAll('#am-cf-' + cfId);
		for (var i = 0; i < nodes.length; i++) {
			enhance(nodes[i]);
		}
	}

	var scanTimer = null;
	function scheduleScan() {
		if (scanTimer) {
			return;
		}
		scanTimer = window.setTimeout(function () {
			scanTimer = null;
			scan();
		}, 50);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', scheduleScan);
	} else {
		scheduleScan();
	}

	document.addEventListener(
		'click',
		function (e) {
			var input = document.querySelector('.awcl-birthday-input');
			if (!input) {
				return;
			}
			writeBirthday(input.closest('[id^="am-cf-"]') || input.parentElement, input.value);
		},
		true
	);

	var observer = new MutationObserver(scheduleScan);
	observer.observe(document.documentElement, { childList: true, subtree: true });
})();
