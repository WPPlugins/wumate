/**
 * Wumate settings page.
 *
 * Sections (top nav) and their tabs (sidebar) switch without a reload and
 * keep the URL in sync (?tab=…&sub=…). One form holds everything: the Save
 * button in the header saves it over AJAX. Settings search looks through
 * every section, the Modules screen switches modules on and off straight away.
 */
(function ($) {
	'use strict';

	var cfg  = window.WumateAdmin || {};
	var i18n = cfg.i18n || {};

	function t(key, fallback) {
		return i18n[key] || fallback;
	}

	function sprintf(str) {
		var args = Array.prototype.slice.call(arguments, 1);
		var i = 0;
		return String(str).replace(/%(\d+\$)?[sd]/g, function (m, pos) {
			var idx = pos ? parseInt(pos, 10) - 1 : i++;
			return args[idx] !== undefined ? args[idx] : '';
		});
	}

	$(function () {
		var $form = $('#wumate-settings-form');
		if (!$form.length) {
			return;
		}

		var $saveBtn   = $form.find('.wumate-save-btn');
		var $saveLabel = $saveBtn.find('.wumate-save-btn__label');
		var $dirty     = $form.find('.wumate-dirty');
		var $toast     = $form.find('.wumate-toast');
		var isDirty    = false;
		var modulesChanged = false;
		var toastTimer = null;

		/* =========================
		 * Toast
		 * ========================= */
		function toast(message, isError) {
			clearTimeout(toastTimer);
			$toast.toggleClass('is-error', !!isError)
				.find('.dashicons').attr('class', 'dashicons ' + (isError ? 'dashicons-warning' : 'dashicons-yes-alt'));
			$toast.find('.wumate-toast__text').text(message);
			$toast.prop('hidden', false).addClass('is-visible');
			toastTimer = setTimeout(function () {
				$toast.removeClass('is-visible');
				setTimeout(function () { $toast.prop('hidden', true); }, 250);
			}, isError ? 5000 : 2500);
		}

		/* =========================
		 * Unsaved changes
		 * ========================= */
		function setDirty(state) {
			isDirty = !!state;
			$dirty.prop('hidden', !isDirty);
			$saveBtn.toggleClass('is-dirty', isDirty);
		}

		// Inputs that are not settings (searches, module switches) do not count.
		var NOT_SETTINGS = '.wumate-search__input, .wumate-module-search__input, .wumate-module-toggle, .wumate-tools input, [data-wumate-ignore-dirty]';

		$form.on('input change', 'input, select, textarea', function () {
			if (!$(this).is(NOT_SETTINGS)) {
				setDirty(true);
			}
		});
		// Builders (repeaters, tables, sortable lists) change hidden inputs from script.
		$form.on('click', '.wumate-repeater button, .wumate-table-builder button, .wumate-trust-list button, .wumate-image-field button, .wumate-media-gallery-select, .wumate-media-gallery-clear', function () {
			setDirty(true);
		});
		$form.on('sortupdate', function () { setDirty(true); });

		$(window).on('beforeunload', function (e) {
			if (isDirty) {
				e.preventDefault();
				e.returnValue = t('unsavedLeave', 'You have unsaved changes. Leave anyway?');
				return e.returnValue;
			}
		});

		/* =========================
		 * Save (AJAX)
		 * ========================= */
		function collect() {
			var data = {};
			$.each($form.serializeArray(), function (_, item) {
				data[item.name] = item.value;
			});
			return data;
		}

		function save() {
			$form.trigger('wumate:before-save');
			$saveBtn.prop('disabled', true).addClass('is-busy');
			$saveLabel.text(t('saving', 'Saving…'));

			return $.post(cfg.ajaxUrl, {
				action: 'wumate_save_settings',
				nonce: cfg.nonce,
				data: collect()
			}).always(function () {
				$saveBtn.prop('disabled', false).removeClass('is-busy');
				$saveLabel.text(t('save', 'Save changes'));
			});
		}

		function saveFailed(resp) {
			toast((resp && resp.data && resp.data.message) ? resp.data.message : t('saveFailed', 'Save failed. Please try again.'), true);
		}

		// Run after a successful save (set by reloadInto()).
		var afterSave = null;

		// Any submit: header button, Enter in a text field, Ctrl/Cmd+S.
		// The builders sync their hidden inputs in a capture-phase submit
		// listener, so saves always go through a real submit event.
		$form.on('submit', function (e) {
			e.preventDefault();
			save().done(function (resp) {
				if (resp && resp.success) {
					setDirty(false);
					syncCardsFromForm();
					if (afterSave) {
						afterSave();
						return;
					}
					toast(t('saved', 'Settings saved'));
					return;
				}
				afterSave = null;
				saveFailed(resp);
			}).fail(function () {
				afterSave = null;
				saveFailed();
			});
		});

		function submitForm() {
			if (typeof $form[0].requestSubmit === 'function') {
				$form[0].requestSubmit();
			} else {
				$form[0].dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
			}
		}

		$(document).on('keydown', function (e) {
			if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 's' || e.key === 'S')) {
				e.preventDefault();
				submitForm();
			}
		});

		/* =========================
		 * Sections and tabs
		 * ========================= */
		function updateUrl(tab, sub) {
			var url = new URL(window.location.href);
			url.searchParams.set('tab', tab);
			if (sub) {
				url.searchParams.set('sub', sub);
			} else {
				url.searchParams.delete('sub');
			}
			window.history.replaceState({}, '', url);
		}

		function currentSub(tab) {
			return $form.find('.wumate-tab-panel[data-tab="' + tab + '"] .wumate-panel:not([hidden])').data('sub') || '';
		}

		function showSub(tab, sub) {
			var $section = $form.find('.wumate-tab-panel[data-tab="' + tab + '"] .wumate-section');
			if (!$section.length) {
				return '';
			}
			var $target = sub ? $section.find('.wumate-panel[data-sub="' + sub + '"]') : $();
			if (!$target.length) {
				$target = $section.find('.wumate-panel:not([hidden])').first();
			}
			if (!$target.length) {
				$target = $section.find('.wumate-panel').first();
			}
			sub = $target.data('sub');
			$section.find('.wumate-panel').prop('hidden', true);
			$target.prop('hidden', false);
			$section.find('.wumate-subnav__link').removeClass('is-active').removeAttr('aria-current');
			$section.find('.wumate-subnav__link[data-sub="' + sub + '"]').addClass('is-active').attr('aria-current', 'true');
			return sub;
		}

		function reloadInto(tab, sub) {
			var url = new URL(window.location.href);
			url.searchParams.set('tab', tab);
			if (sub) { url.searchParams.set('sub', sub); } else { url.searchParams.delete('sub'); }
			var go = function () {
				setDirty(false);
				window.location.assign(url.toString());
			};
			if (!isDirty) {
				go();
				return;
			}
			// Keep unsaved edits: save first, then reload.
			afterSave = go;
			submitForm();
		}

		function showTab(tab, sub) {
			var $panel = $form.find('.wumate-tab-panel[data-tab="' + tab + '"]');
			if (!$panel.length) {
				return;
			}
			// Module changes add or remove settings tabs, which are built on page load.
			if (modulesChanged && tab !== 'modules') {
				reloadInto(tab, sub);
				return;
			}
			$form.find('.wumate-tab-panel').prop('hidden', true);
			$panel.prop('hidden', false);
			$form.find('.wumate-nav__link').removeClass('is-active').removeAttr('aria-current');
			$form.find('.wumate-nav__link[data-tab="' + tab + '"]').addClass('is-active').attr('aria-current', 'page');
			sub = showSub(tab, sub);
			updateUrl(tab, sub);
			revealActiveNav();
		}

		// Narrow screens: the nav and the tab chips scroll sideways; keep the
		// active ones in view.
		function revealInRow($list, $active) {
			if (!$list.length || !$active.length || $list[0].scrollWidth <= $list[0].clientWidth) {
				return;
			}
			var list = $list[0].getBoundingClientRect();
			var item = $active[0].getBoundingClientRect();
			if (item.left < list.left || item.right > list.right) {
				$list.scrollLeft($list.scrollLeft() + (item.left - list.left) - 16);
			}
		}

		function revealActiveNav() {
			revealInRow($form.find('.wumate-nav__list'), $form.find('.wumate-nav__link.is-active'));
			$form.find('.wumate-tab-panel:not([hidden]) .wumate-subnav__list').each(function () {
				revealInRow($(this), $(this).find('.is-active'));
			});
		}

		$form.on('click', '.wumate-nav__link', function (e) {
			if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) {
				return; // open in a new tab
			}
			e.preventDefault();
			var tab = $(this).data('tab');
			showTab(tab, currentSub(tab));
		});

		$form.on('click', '.wumate-subnav__link', function (e) {
			if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) {
				return;
			}
			e.preventDefault();
			var tab = $(this).closest('.wumate-tab-panel').data('tab');
			var sub = showSub(tab, $(this).data('sub'));
			updateUrl(tab, sub);
			revealActiveNav();
			var $title = $form.find('.wumate-tab-panel[data-tab="' + tab + '"] .wumate-panel[data-sub="' + sub + '"] .wumate-panel__title');
			if ($title.length && $title[0].getBoundingClientRect().top < 0) {
				$title[0].scrollIntoView({ block: 'start', behavior: 'smooth' });
			}
		});

		$form.on('click', '.wumate-module-card__settings', function (e) {
			if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) {
				return;
			}
			e.preventDefault();
			showTab($(this).data('tab'), $(this).data('sub'));
			window.scrollTo(0, 0);
		});

		revealActiveNav();

		/* =========================
		 * Conditional fields
		 * ========================= */
		// data-depends-val may list several values ("a,b"). A field is also
		// hidden when the field it depends on is itself hidden (chained deps).
		// Rows that need another setting on are indented under it. Settings that
		// only need the module's own main switch stay flush: almost every row
		// of a module depends on it, so indenting them adds nothing.
		var enableOptions = $form.data('enable-options') || [];
		$form.find('.wooast_field[data-depends-on]').each(function () {
			if (enableOptions.indexOf(String($(this).data('depends-on'))) === -1) {
				$(this).closest('tr').addClass('wumate-row--dependent');
			}
		});

		function evaluateDependencies() {
			for (var pass = 0; pass < 3; pass++) {
				$form.find('.wooast_field[data-depends-on]').each(function () {
					var $field = $(this);
					var $controller = $('#' + $field.data('depends-on'));
					var expected = String($field.data('depends-val')).split(',');
					var current = '';
					var controllerShown = true;

					if ($controller.length) {
						current = $controller.is(':checkbox')
							? ($controller.is(':checked') ? '1' : '0')
							: String($controller.val() || '');
						var $ctrlRow = $controller.closest('tr');
						controllerShown = !$ctrlRow.length || $ctrlRow.css('display') !== 'none';
					}

					$field.closest('tr').toggle(controllerShown && expected.indexOf(current) !== -1);
				});
			}
			// A card whose rows are all hidden would show as an empty box.
			$form.find('.wumate-panel .form-table').each(function () {
				var $rows = $(this).children('tbody').children('tr');
				$(this).toggleClass('is-empty', $rows.length > 0 && !$rows.filter(function () { return this.style.display !== 'none'; }).length);
			});
		}

		evaluateDependencies();
		$form.on('change', '.wooast_field input, .wooast_field select', evaluateDependencies);

		/* =========================
		 * Settings search
		 * ========================= */
		var $search  = $('#wumate-settings-search');
		var $results = $('#wumate-search-results');
		var index    = null;
		var activeResult = -1;

		function buildIndex() {
			index = [];
			$form.find('.wumate-tab-panel').each(function () {
				var $tabPanel = $(this);
				var tab = $tabPanel.data('tab');
				var tabLabel = $tabPanel.data('label');
				if (tab === 'modules') {
					return;
				}
				$tabPanel.find('.wumate-panel').each(function () {
					var $panel = $(this);
					var sub = $panel.data('sub');
					var panelTitle = $panel.data('title');
					index.push({ tab: tab, sub: sub, label: panelTitle, where: tabLabel, $row: null, text: (panelTitle + ' ' + $panel.find('.wumate-panel__desc').text()).toLowerCase() });
					$panel.find('.form-table > tbody > tr').each(function () {
						var $row = $(this);
						var label = String($row.children('th').first().text()).trim();
						if (!label) {
							return;
						}
						var desc = String($row.find('.description').first().text()).trim();
						index.push({ tab: tab, sub: sub, label: label, where: tabLabel + ' › ' + panelTitle, $row: $row, text: (label + ' ' + desc + ' ' + panelTitle).toLowerCase() });
					});
				});
			});
		}

		function closeResults() {
			$results.prop('hidden', true).empty();
			$search.attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
			activeResult = -1;
		}

		function renderResults(q) {
			if (!index) {
				buildIndex();
			}
			var words = q.toLowerCase().split(/\s+/).filter(Boolean);
			if (!words.length) {
				closeResults();
				return;
			}
			var phrase = words.join(' ');
			var hits = index.filter(function (item) {
				return words.every(function (w) { return item.text.indexOf(w) !== -1; });
			}).map(function (item, i) {
				// Matches in the setting's own name come first.
				var label = item.label.toLowerCase();
				var score = label.indexOf(phrase) === 0 ? 4
					: label.indexOf(phrase) !== -1 ? 3
					: words.every(function (w) { return label.indexOf(w) !== -1; }) ? 2 : 1;
				return { item: item, score: score, i: i };
			}).sort(function (a, b) {
				return (b.score - a.score) || (a.i - b.i);
			}).slice(0, 12).map(function (h) { return h.item; });

			$results.empty();
			if (!hits.length) {
				$results.append($('<div class="wumate-search__empty"/>').text(t('noResults', 'No settings match your search.')));
			}
			$.each(hits, function (i, hit) {
				var $opt = $('<button type="button" class="wumate-search__result" role="option"/>')
					.attr('id', 'wumate-search-result-' + i)
					.data('hit', hit);
				$opt.append($('<span class="wumate-search__result-label"/>').text(hit.label));
				$opt.append($('<span class="wumate-search__result-where"/>').text(hit.where));
				$results.append($opt);
			});
			$results.prop('hidden', false);
			$search.attr('aria-expanded', 'true');
			activeResult = -1;
		}

		function goToHit(hit) {
			closeResults();
			$search.val('');
			showTab(hit.tab, hit.sub);
			if (modulesChanged && hit.tab !== 'modules') {
				return; // reloading
			}
			if (hit.$row && hit.$row.length) {
				var $row = hit.$row;
				if (!$row.is(':visible')) {
					return;
				}
				$row[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
				$row.addClass('wumate-row--found');
				setTimeout(function () { $row.removeClass('wumate-row--found'); }, 2200);
				$row.find('input:not([type=hidden]), select, textarea').first().trigger('focus');
			} else {
				window.scrollTo({ top: 0, behavior: 'smooth' });
			}
		}

		function highlight(i) {
			var $opts = $results.find('.wumate-search__result');
			if (!$opts.length) {
				return;
			}
			activeResult = (i + $opts.length) % $opts.length;
			$opts.removeClass('is-active').attr('aria-selected', 'false');
			var $cur = $opts.eq(activeResult).addClass('is-active').attr('aria-selected', 'true');
			$search.attr('aria-activedescendant', $cur.attr('id'));
			$cur[0].scrollIntoView({ block: 'nearest' });
		}

		$search.on('input', function () { renderResults(String(this.value).trim()); });
		$search.on('focus', function () {
			if (String(this.value).trim()) { renderResults(String(this.value).trim()); }
		});
		$search.on('keydown', function (e) {
			if (e.key === 'ArrowDown') { e.preventDefault(); highlight(activeResult + 1); }
			else if (e.key === 'ArrowUp') { e.preventDefault(); highlight(activeResult - 1); }
			else if (e.key === 'Escape') { closeResults(); }
			else if (e.key === 'Enter') {
				e.preventDefault(); // never submit the form from here
				var $opts = $results.find('.wumate-search__result');
				var $pick = activeResult >= 0 ? $opts.eq(activeResult) : $opts.first();
				if ($pick.length) { goToHit($pick.data('hit')); }
			}
		});
		$results.on('mousedown', '.wumate-search__result', function (e) {
			e.preventDefault(); // keep focus, avoid blur closing first
			goToHit($(this).data('hit'));
		});
		$search.on('blur', function () { setTimeout(closeResults, 150); });

		// "/" focuses the search (like many admin tools), unless typing somewhere.
		$(document).on('keydown', function (e) {
			if (e.key === '/' && !$(e.target).is('input, textarea, select, [contenteditable]')) {
				e.preventDefault();
				$search.trigger('focus');
			}
		});

		/* =========================
		 * Modules screen
		 * ========================= */
		var moduleFilter = 'all';

		function filterModules() {
			var q = String($form.find('.wumate-module-search__input').val() || '').trim().toLowerCase();
			var $cards = $form.find('.wumate-module-card');
			var shown = 0;
			$cards.each(function () {
				var $card = $(this);
				var text = String($card.data('search') || '');
				var matchText = !q || text.indexOf(q) !== -1 || text.replace(/\s+/g, '').indexOf(q.replace(/\s+/g, '')) !== -1;
				var on = $card.hasClass('is-on');
				var matchState = moduleFilter === 'all' || (moduleFilter === 'on' ? on : !on);
				var show = matchText && matchState;
				$card.prop('hidden', !show);
				if (show) { shown++; }
			});
			$form.find('.wumate-module-group').each(function () {
				$(this).prop('hidden', !$(this).find('.wumate-module-card:not([hidden])').length);
			});
			$form.find('.wumate-module-search__empty').prop('hidden', shown !== 0);
			$form.find('.wumate-module-search__count').text(q || moduleFilter !== 'all' ? sprintf(t('count', '%1$d of %2$d'), shown, $cards.length) : '');
		}

		$form.on('input', '.wumate-module-search__input', filterModules);
		$form.on('keydown', '.wumate-module-search__input', function (e) {
			if (e.key === 'Enter') { e.preventDefault(); }
		});
		$form.on('click', '.wumate-segmented__btn', function () {
			moduleFilter = $(this).data('filter');
			$(this).addClass('is-active').attr('aria-pressed', 'true')
				.siblings().removeClass('is-active').attr('aria-pressed', 'false');
			filterModules();
		});

		function setCardState($card, on) {
			$card.toggleClass('is-on', on);
			$card.find('.wumate-module-toggle').prop('checked', on);
			$card.find('.wumate-module-status').text(on ? t('on', 'On') : t('off', 'Off')).toggleClass('is-enabled', on);
			$form.find('.wumate-modules__on-count').text($form.find('.wumate-module-card.is-on').length);
		}

		// After a save, cards follow the "enable" switches inside the settings.
		function syncCardsFromForm() {
			$form.find('.wumate-module-toggle[data-enable-option]').each(function () {
				var opt = $(this).data('enable-option');
				if (!opt) { return; }
				var $box = $('#' + opt);
				if ($box.length && $box.is(':checkbox')) {
					setCardState($(this).closest('.wumate-module-card'), $box.is(':checked'));
				}
			});
		}

		$form.on('change', '.wumate-module-toggle', function () {
			var $toggle = $(this);
			var $card = $toggle.closest('.wumate-module-card');
			var on = $toggle.is(':checked');
			var name = String($card.find('.wumate-module-name').text()).trim();

			$toggle.prop('disabled', true);
			$card.addClass('is-busy');

			$.post(cfg.ajaxUrl, {
				action: 'wumate_toggle_module',
				nonce: cfg.nonce,
				module_id: $toggle.data('module-id'),
				enabled: on ? 1 : 0
			}).done(function (resp) {
				if (!resp || !resp.success) {
					setCardState($card, !on);
					toast((resp && resp.data && resp.data.message) ? resp.data.message : t('toggleFailed', 'Could not change the module.'), true);
					return;
				}
				setCardState($card, on);
				// Keep the matching switch inside the settings form in step,
				// so a later Save does not undo this change.
				if (resp.data.enable_option) {
					$('#' + resp.data.enable_option).prop('checked', on).trigger('wumate:synced');
					evaluateDependencies();
				}
				if (resp.data.reload) {
					modulesChanged = true;
					$card.find('.wumate-module-card__settings, .wumate-module-card__note').remove();
				}
				toast(sprintf(on ? t('moduleOn', '%s is on') : t('moduleOff', '%s is off'), name));
				filterModules();
			}).fail(function () {
				setCardState($card, !on);
				toast(t('toggleFailed', 'Could not change the module.'), true);
			}).always(function () {
				$toggle.prop('disabled', false);
				$card.removeClass('is-busy');
			});
		});

		/* =========================
		 * Dialogs (reset)
		 * ========================= */
		var lastFocus = null;

		function openDialog($modal) {
			lastFocus = document.activeElement;
			$modal.addClass('is-open').attr('aria-hidden', 'false').show();
			$modal.find('button').last().trigger('focus');
		}

		function closeDialog($modal) {
			$modal.removeClass('is-open').attr('aria-hidden', 'true').hide();
			if (lastFocus) { $(lastFocus).trigger('focus'); }
		}

		var $resetModal = $('#wumate-reset-modal');

		$(document).on('click', '.wumate-reset-btn', function (e) {
			e.preventDefault();
			$resetModal.find('.wumate-reset-status').hide().text('');
			openDialog($resetModal);
		});
		$(document).on('click', '[data-wumate-reset-close], [data-wumate-reset-cancel], #wumate-reset-modal .wumate-help-modal__overlay', function () {
			closeDialog($resetModal);
		});
		$(document).on('keyup', function (e) {
			if (e.key === 'Escape' && $resetModal.hasClass('is-open')) {
				closeDialog($resetModal);
			}
		});

		$(document).on('click', '[data-wumate-reset-confirm]', function () {
			var $status = $resetModal.find('.wumate-reset-status');
			$status.show().text(t('resetting', 'Resetting…'));

			$.post(cfg.ajaxUrl, { action: 'wumate_reset_settings', nonce: cfg.nonce })
				.done(function (resp) {
					if (resp && resp.success) {
						$status.text(t('resetDone', 'Reset complete. Reloading…'));
						setDirty(false);
						window.location.reload();
						return;
					}
					$status.text((resp && resp.data && resp.data.message) ? resp.data.message : t('resetFailed', 'Reset failed.'));
				})
				.fail(function () {
					$status.text(t('resetFailed', 'Reset failed.'));
				});
		});

		/* =========================
		 * Media gallery field (payment logos)
		 * ========================= */
		var mediaFrame = null;
		$(document).on('click', '.wumate-media-gallery-select', function (e) {
			e.preventDefault();
			var target = $(this).data('target');
			var $input = $('#' + target);
			var $preview = $('.wumate-media-gallery-preview[data-target="' + target + '"]');

			mediaFrame = wp.media({
				title: t('mediaTitle', 'Select payment logos'),
				button: { text: t('mediaButton', 'Use selected logos') },
				multiple: true
			});

			mediaFrame.on('select', function () {
				var ids = [];
				$preview.empty();
				mediaFrame.state().get('selection').each(function (attachment) {
					attachment = attachment.toJSON();
					if (attachment && attachment.id) {
						ids.push(attachment.id);
						var thumb = (attachment.sizes && attachment.sizes.thumbnail) ? attachment.sizes.thumbnail.url : attachment.url;
						$preview.append($('<span class="wumate-media-gallery-thumb"/>').append($('<img alt=""/>').attr('src', thumb)));
					}
				});
				$input.val(ids.join(','));
				setDirty(true);
			});

			mediaFrame.open();
		});

		$(document).on('click', '.wumate-media-gallery-clear', function (e) {
			e.preventDefault();
			var target = $(this).data('target');
			$('#' + target).val('');
			$('.wumate-media-gallery-preview[data-target="' + target + '"]').empty();
		});
	});

})(jQuery);
