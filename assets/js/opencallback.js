// Open Queue Callback: page scripts. License: GPLv3 or later, see LICENSE.

function ocbAjax(command, data, done) {
	$.post('ajax.php?module=opencallback&command=' + command, data || {}, function (r) {
		done(r || {});
	}, 'json').fail(function () {
		done({status: false, message: _('The request failed.')});
	});
}

function ocbActions(value) {
	return '<a href="?display=opencallback&view=form&id=' + value + '"><i class="fa fa-edit"></i></a> '
		+ '<a href="?display=opencallback&action=delete&id=' + value + '" class="delAction"><i class="fa fa-trash"></i></a>';
}

function ocbState(value) {
	var names = {
		held: _('Waiting for their turn'), calling: _('Being called'), lost: _('Place kept'), done: _('Answered'),
		failed: _('Not reached'), expired: _('Gave up'), cancelled: _('Cancelled'), abandoned: _('Did not come back')
	};
	return names[value] || value;
}

function ocbVia(value) {
	var names = {ivr: _('Phone menu'), sms: _('Text, on the line'), lost: _('Text, after a lost call'), staff: _('Staff')};
	return names[value] || '';
}

function ocbDirection(value) {
	return value === 'in' ? _('In') : _('Out');
}

function ocbTraceAction(value) {
	return '<a href="#" class="ocb-trace" data-id="' + value + '" title="' + _('What happened') + '"><i class="fa fa-list-alt"></i></a>';
}

function ocbPendingActions(value) {
	return ocbTraceAction(value)
		+ ' <a href="#" class="ocb-callnow" data-id="' + value + '" title="' + _('Call now') + '"><i class="fa fa-phone"></i></a>'
		+ ' <a href="#" class="ocb-cancel" data-id="' + value + '" title="' + _('Cancel') + '"><i class="fa fa-times"></i></a>';
}

function ocbCheckProfile(form) {
	if ($.trim(form.name.value) === '') {
		return warnInvalid(form.name, _('Please give the profile a name.'));
	}
	var bad = null;
	$(form).find('input[name=cbstarttime], input[name=cbendtime]').each(function () {
		if (!/^([01]?\d|2[0-3]):[0-5]\d$/.test($.trim(this.value))) {
			bad = bad || this;
		}
	});
	if (bad) {
		return warnInvalid(bad, _('Please give the time as hours and minutes, like 09:00.'));
	}
	return true;
}

$(function () {
	// Profile list: a row in the side list opens that profile.
	$('#ocb-rnav').on('click-row.bs.table', function (e, row) {
		window.location = '?display=opencallback&view=form&id=' + row.id;
	});

	// Start or restart the service.
	$('#ocb-service').on('click', function () {
		var button = $(this).prop('disabled', true);
		ocbAjax('service', {}, function () {
			window.location.reload();
		});
	});

	// Settings: show only the chosen provider's fields.
	function providerFields() {
		var chosen = $('#sms_provider').val();
		$('.ocb-provider').each(function () {
			$(this).toggle($(this).data('provider') === chosen);
		});
	}
	if ($('#sms_provider').length) {
		$('#sms_provider').on('change', providerFields);
		providerFields();
	}
	$('#ocb-test-send').on('click', function () {
		$('#ocb-test-result').text(_('Sending...'));
		ocbAjax('testtext', {number: $('#ocb-test-number').val()}, function (r) {
			$('#ocb-test-result').text(r.message || '');
		});
	});
	$('#ocb-check').on('click', function () {
		$('#ocb-test-result').text(_('Checking...'));
		ocbAjax('checkprovider', {}, function (r) {
			$('#ocb-test-result').text(r.message || '');
		});
	});

	// Messages: count the characters, so each text stays one text where it can.
	$('.ocb-count').each(function () {
		var out = $(this), field = $('#' + out.data('for'));
		function count() {
			var n = field.val().length;
			out.text(n + ' ' + _('characters') + (n > 160 ? ' - ' + _('more than one text') : ''));
		}
		field.on('input', count);
		count();
	});

	// Report.
	$('.ocb-refresh').on('click', function () {
		$($(this).data('table')).bootstrapTable('refresh');
	});
	$('.ocb-clear').on('click', function () {
		var kind = $(this).data('kind');
		if (!confirm(_('Remove everything in this list?'))) {
			return;
		}
		ocbAjax('clear', {kind: kind}, function () {
			$('#ocbr-table-' + kind).bootstrapTable('refresh');
		});
	});
	$(document).on('click', '.ocb-cancel', function (e) {
		e.preventDefault();
		if (!confirm(_('Cancel this call back? The caller is told by text.'))) {
			return;
		}
		ocbAjax('cancel', {id: $(this).data('id')}, function () {
			$('#ocbr-table-pending').bootstrapTable('refresh');
		});
	});
	$(document).on('click', '.ocb-callnow', function (e) {
		e.preventDefault();
		ocbAjax('callnow', {id: $(this).data('id')}, function () {
			$('#ocbr-table-pending').bootstrapTable('refresh');
		});
	});
	$(document).on('click', '.ocb-trace', function (e) {
		e.preventDefault();
		ocbAjax('trace', {id: $(this).data('id')}, function (r) {
			var lines = [];
			$.each(r.events || [], function (i, ev) {
				lines.push(new Date(ev.at * 1000).toLocaleString() + '  ' + ev.event + (ev.detail ? ': ' + ev.detail : ''));
			});
			$.each(r.texts || [], function (i, t) {
				lines.push(new Date(t.at * 1000).toLocaleString() + '  ' + (t.direction === 'in' ? _('text in') : _('text out'))
					+ ' [' + t.status + ']: ' + t.body);
			});
			lines.sort();
			$('#ocb-trace-body').text(lines.join('\n') || _('Nothing recorded.'));
			$('#ocb-trace').modal('show');
		});
	});
});
