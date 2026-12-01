(function () {
	'use strict';

	/**
	 * Client feedback helpers for Quote Builder item defaults.
	 *
	 * The main item configuration script builds these selects dynamically, so
	 * this runs after its DOMContentLoaded setup has finished.
	 */
	function initBuilderSelectionDefaults() {
		var form = document.querySelector('.qs-builder-form');
		if (!form) return;

		function configField(root, key) {
			return root ? root.querySelector('[data-item-config-field="' + key + '"]') : null;
		}


		// A brand-new quote must start with headings/placeholders rather than
		// silently selecting the first Profile/Timber/Handle/Finish option.
		var params = new URLSearchParams(window.location.search);
		var isFreshQuote = !params.get('quote_id') && !form.querySelector('.qs-repeater-row');
		if (isFreshQuote) {
			form.querySelectorAll('.qs-item-editor, .qs-component-editor').forEach(function (root) {
				['door_profile', 'timber', 'handle_profile', 'finish', 'paint_colour'].forEach(function (key) {
					var input = configField(root, key);
					if (input) input.value = '';
				});
				var paint = configField(root, 'paint_colour');
				if (paint) {
					paint.hidden = true;
					paint.disabled = true;
				}
				var finish = configField(root, 'finish');
				if (finish) {
					finish.hidden = false;
					finish.disabled = false;
				}
			});
		}

		// Builder should show the same End Panel guidance already shown on the
		// Review page and quotation PDF.
		var endPanels = form.querySelector('.qs-end-panels');
		if (endPanels && !endPanels.querySelector('.qs-flat-panel-note')) {
			var heading = endPanels.querySelector('h3');
			var note = document.createElement('p');
			note.className = 'qs-grain-note qs-flat-panel-note';
			note.textContent = 'Flat panels / no profile';
			if (heading) heading.insertAdjacentElement('afterend', note);
			else endPanels.insertBefore(note, endPanels.firstChild);
		}
	}


	function init() {
		window.setTimeout(initBuilderSelectionDefaults, 0);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
}());
