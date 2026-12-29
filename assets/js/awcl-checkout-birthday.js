/* global awclCheckoutBirthday */
(function () {
	'use strict';

	var SELECTOR = [
		'input[id*="awcl-birthday"]',
		'input[id*="awcl_birthday"]',
		'input[id*="awcl/birthday"]',
		'input[name*="awcl/birthday"]',
		'input[name*="awcl-birthday"]',
		'input[name*="awcl_birthday"]',
		'select[id*="awcl-birthday"]',
		'select[name*="awcl/birthday"]',
		'.wc-block-components-address-form__awcl-birthday input',
		'#order-fields input[type="date"]'
	].join(', ');

	function getPromoText() {
		if (typeof window.awclCheckoutBirthday !== 'undefined' && window.awclCheckoutBirthday && window.awclCheckoutBirthday.promoText) {
			return String(window.awclCheckoutBirthday.promoText).trim();
		}
		return '';
	}

	function injectPromo() {
		if (document.querySelector('.awcl-checkout-birthday-promo')) {
			return true;
		}
		var promoText = getPromoText();
		if (!promoText) {
			return false;
		}
		var field = document.querySelector(SELECTOR);
		if (!field) {
			return false;
		}
		var wrapper = field.closest(
			'.wc-block-components-address-form__awcl-birthday, .wc-block-components-text-input, .wc-block-components-date-input, .wc-block-components-select-input, .wc-block-components-combobox, .form-row'
		) || field.parentElement;
		if (!wrapper || !wrapper.parentElement) {
			return false;
		}
		var p = document.createElement('p');
		p.className = 'awcl-checkout-birthday-promo';
		p.textContent = promoText;
		wrapper.parentElement.insertBefore(p, wrapper);
		return true;
	}

	var rafPending = false;

	function scheduleInject() {
		if (rafPending || document.querySelector('.awcl-checkout-birthday-promo')) {
			return;
		}
		rafPending = true;
		var run = function () {
			rafPending = false;
			injectPromo();
		};
		if (typeof window.requestAnimationFrame === 'function') {
			window.requestAnimationFrame(run);
		} else {
			window.setTimeout(run, 50);
		}
	}

	function start() {
		injectPromo();
		if (document.body && typeof MutationObserver === 'function') {
			var observer = new MutationObserver(scheduleInject);
			observer.observe(document.body, { childList: true, subtree: true });
		}
		window.setTimeout(injectPromo, 400);
		window.setTimeout(injectPromo, 1500);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
	window.addEventListener('load', injectPromo);
})();
