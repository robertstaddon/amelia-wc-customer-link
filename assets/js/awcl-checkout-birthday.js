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
		var monthField = document.querySelector('[id*="awcl-birthday-month"], [name*="awcl/birthday-month"]');
		if (!monthField) {
			return false;
		}
		var wrapper = monthField.closest('.wc-block-components-select-input, .wc-block-components-combobox, .form-row') || monthField.parentElement;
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
