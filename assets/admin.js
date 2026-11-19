/* global CDM, jQuery, wp */
(function ($) {
	'use strict';

	function fmtSize(b) {
		if (b < 1024) return b + ' B';
		var u = ['KB', 'MB', 'GB'], i = -1;
		do { b /= 1024; i++; } while (b >= 1024 && i < u.length - 1);
		return b.toFixed(b < 10 ? 1 : 0) + ' ' + u[i];
	}
	function esc(s) { return $('<div>').text(s).html(); }

	/* ---------------- Bulk upload stranica ---------------- */
	var $drop = $('#cdm-dropzone');
	if ($drop.length) {
		var queue = [], running = false;
		var $input = $('#cdm-files'), $tbody = $('#cdm-queue tbody');

		$('input[name="cdm_mode"]').on('change', function () {
			$('#cdm-package-title-wrap').toggle(this.value === 'package');
		});

		$('#cdm-pick').on('click', function () { $input.trigger('click'); });
		$input.on('change', function () { addFiles(this.files); this.value = ''; });

		$drop.on('dragover dragenter', function (e) { e.preventDefault(); $drop.addClass('is-over'); })
			.on('dragleave dragend drop', function (e) { e.preventDefault(); $drop.removeClass('is-over'); })
			.on('drop', function (e) { addFiles(e.originalEvent.dataTransfer.files); });

		function addFiles(list) {
			$.each(list, function (_, f) {
				var item = { file: f, status: 'waiting' };
				item.$row = $('<tr><td>' + esc(f.name) + '</td><td>' + fmtSize(f.size) + '</td>' +
					'<td class="cdm-status"><span class="cdm-bar"><span></span></span> <em>Čeka</em></td>' +
					'<td><button type="button" class="button-link cdm-del">✕</button></td></tr>');
				if (f.size > CDM.maxUpload) {
					item.status = 'error';
					setStatus(item, 'error', 'Prevelika (max ' + CDM.maxUploadHr + ')');
				}
				item.$row.find('.cdm-del').on('click', function () {
					if (item.status === 'uploading') return;
					queue.splice(queue.indexOf(item), 1);
					item.$row.remove();
					refresh();
				});
				queue.push(item);
				$tbody.append(item.$row);
			});
			refresh();
		}

		function setStatus(item, cls, text) {
			item.$row.find('.cdm-status').attr('class', 'cdm-status is-' + cls).find('em').html(text);
		}

		function refresh() {
			var waiting = queue.filter(function (i) { return i.status === 'waiting'; }).length;
			$('#cdm-queue').toggle(queue.length > 0);
			$('#cdm-start').prop('disabled', running || !waiting).text(waiting ? 'Učitaj (' + waiting + ')' : 'Učitaj');
			$('#cdm-clear').prop('disabled', running || !queue.length);
		}

		$('#cdm-clear').on('click', function () { queue = []; $tbody.empty(); $('#cdm-summary').text(''); refresh(); });

		$('#cdm-add-cat').on('click', function () {
			var name = $.trim($('#cdm-new-cat').val());
			if (!name) return;
			var $btn = $(this).prop('disabled', true);
			$.post(CDM.ajaxUrl, {
				action: 'cdm_create_category', nonce: CDM.nonce,
				name: name, parent: $('#cdm-new-cat-parent').val()
			}).done(function (r) {
				if (!r.success) { alert(r.data.message); return; }
				$('#cdm-no-cats').remove();
				var $cb = $('#cdm-cats input[value="' + r.data.id + '"]');
				if (!$cb.length) {
					var $ul = $('#cdm-cats > ul');
					if (!$ul.length) $ul = $('<ul>').appendTo('#cdm-cats');
					$cb = $('<input type="checkbox" name="cdm_cat[]">').val(r.data.id);
					$('<li>').append($('<label>').append($cb, ' ' + esc(r.data.name))).appendTo($ul);
					$('#cdm-new-cat-parent').append($('<option>').val(r.data.id).text(r.data.name));
				}
				$cb.prop('checked', true);
				$('#cdm-new-cat').val('');
			}).fail(function (x) {
				alert((x.responseJSON && x.responseJSON.data && x.responseJSON.data.message) || 'Greška.');
			}).always(function () { $btn.prop('disabled', false); });
		});

		$('#cdm-start').on('click', function () {
			var mode = $('input[name="cdm_mode"]:checked').val();
			if (!$('#cdm-cats input:checked').length &&
				!confirm('Nisi odabrao kategoriju. Nastaviti bez kategorije?')) return;
			running = true;
			refresh();
			var opts = {
				mode: mode,
				status: $('#cdm-status').val(),
				members_only: $('#cdm-members-only').is(':checked') ? 1 : '',
				package_title: $('#cdm-package-title').val(),
				categories: $('#cdm-cats input:checked').map(function () { return this.value; }).get(),
				doc_id: 0
			};
			var ok = 0, fail = 0, lastDoc = null;

			(function next() {
				var item = queue.filter(function (i) { return i.status === 'waiting'; })[0];
				if (!item) {
					running = false;
					refresh();
					var msg = 'Gotovo: ' + ok + ' uspješno' + (fail ? ', ' + fail + ' s greškom' : '') + '.';
					if (mode === 'package' && lastDoc) {
						msg += ' <a href="' + lastDoc.edit_url + '">Otvori paket</a>';
					} else if (ok) {
						msg += ' <a href="edit.php?post_type=cdm_document">Pogledaj dokumente</a>';
					}
					$('#cdm-summary').html(msg);
					return;
				}
				item.status = 'uploading';
				setStatus(item, 'uploading', 'Učitavanje…');

				var fd = new FormData();
				fd.append('action', 'cdm_bulk_upload');
				fd.append('nonce', CDM.nonce);
				fd.append('file', item.file);
				fd.append('mode', opts.mode);
				fd.append('status', opts.status);
				fd.append('members_only', opts.members_only);
				fd.append('package_title', opts.package_title);
				if (mode === 'package' && opts.doc_id) fd.append('doc_id', opts.doc_id);
				opts.categories.forEach(function (c) { fd.append('categories[]', c); });

				var xhr = new XMLHttpRequest();
				xhr.open('POST', CDM.ajaxUrl);
				xhr.upload.onprogress = function (e) {
					if (e.lengthComputable) item.$row.find('.cdm-bar span').css('width', (e.loaded / e.total * 100) + '%');
				};
				xhr.onload = function () {
					var r = null;
					try { r = JSON.parse(xhr.responseText); } catch (e) {}
					if (r && r.success) {
						item.status = 'done'; ok++;
						lastDoc = r.data;
						if (mode === 'package') opts.doc_id = r.data.doc_id;
						setStatus(item, 'done', '✓ <a href="' + r.data.edit_url + '">' + esc(r.data.title) + '</a>');
					} else {
						item.status = 'error'; fail++;
						setStatus(item, 'error', esc((r && r.data && r.data.message) || ('Greška ' + xhr.status)));
					}
					next();
				};
				xhr.onerror = function () {
					item.status = 'error'; fail++;
					setStatus(item, 'error', 'Mrežna greška');
					next();
				};
				xhr.send(fd);
			})();
		});
	}

	/* ---------------- Uređivanje dokumenta ---------------- */
	var $list = $('#cdm-file-list');
	if ($list.length) {
		var $hidden = $('#cdm-files-input'), frame;

		function sync() {
			$hidden.val($list.children('li').map(function () { return $(this).data('id'); }).get().join(','));
		}

		$list.on('click', '.cdm-remove', function () { $(this).closest('li').remove(); sync(); })
			.on('click', '.cdm-up', function () { var li = $(this).closest('li'); li.prev().before(li); sync(); })
			.on('click', '.cdm-down', function () { var li = $(this).closest('li'); li.next().after(li); sync(); });

		$('#cdm-add-files').on('click', function () {
			if (frame) { frame.open(); return; }
			frame = wp.media({ title: 'Odaberi datoteke', button: { text: 'Dodaj' }, multiple: true });
			frame.on('select', function () {
				frame.state().get('selection').each(function (att) {
					var a = att.toJSON();
					if ($list.children('li[data-id="' + a.id + '"]').length) return;
					var ext = (a.filename.split('.').pop() || '').toUpperCase();
					$list.append(
						'<li data-id="' + a.id + '"><span class="cdm-ext">' + esc(ext) + '</span>' +
						'<span class="cdm-name">' + esc(a.filename) + '</span>' +
						'<span class="cdm-size">' + esc(a.filesizeHumanReadable || '') + '</span>' +
						'<button type="button" class="button-link cdm-up">↑</button>' +
						'<button type="button" class="button-link cdm-down">↓</button>' +
						'<button type="button" class="button-link cdm-remove">✕</button></li>'
					);
				});
				sync();
			});
			frame.open();
		});
	}
})(jQuery);
