/* global awclCheckoutBirthday */
(function () {
	'use strict';

	if (typeof window.awclCheckoutBirthday === 'undefined' || !window.awclCheckoutBirthday.promoText) {
		return;
	}

	function injectPromo() {
		if (document.querySelector('.awcl-checkout-birthday-promo')) {
			return true;
		}
		var field = document.querySelector('[id*="awcl-birthday"], [name*="awcl/birthday"]');
		if (!field) {
			return false;
		}
		var wrapper = field.closest('.wc-block-components-text-input, .wc-block-components-date-input, .wc-block-components-select-input, .form-row') || field.parentElement;
		if (!wrapper || !wrapper.parentElement) {
			return false;
		}
		var p = document.createElement('p');
		p.className = 'awcl-checkout-birthday-promo';
		p.textContent = window.awclCheckoutBirthday.promoText;
		wrapper.parentElement.insertBefore(p, wrapper);
		return true;
	}

	if (!injectPromo()) {
		var observer = new MutationObserver(function () {
			if (injectPromo()) {
				observer.disconnect();
			}
		});
		observer.observe(document.body, { childList: true, subtree: true });
	}
})();
