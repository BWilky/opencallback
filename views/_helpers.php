<?php
// Small helpers that write FreePBX's usual form rows.
if (!function_exists('ocb_row')) {
    function ocb_e($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /** One labelled row with its help text. */
    function ocb_row($id, $label, $help, $input)
    {
        return '
	<div class="element-container">
		<div class="row">
			<div class="col-md-12">
				<div class="row">
					<div class="form-group">
						<div class="col-md-3">
							<label class="control-label" for="' . $id . '">' . $label . '</label>
							<i class="fa fa-question-circle fpbx-help-icon" data-for="' . $id . '"></i>
						</div>
						<div class="col-md-9">' . $input . '</div>
					</div>
				</div>
			</div>
		</div>
		<div class="row">
			<div class="col-md-12">
				<span id="' . $id . '-help" class="help-block fpbx-help-block">' . $help . '</span>
			</div>
		</div>
	</div>';
    }

    function ocb_text($id, $value, $more = '')
    {
        return '<input type="text" class="form-control" id="' . $id . '" name="' . $id . '" value="' . ocb_e($value) . '" ' . $more . '>';
    }

    function ocb_password($id, $isSet)
    {
        return '<input type="password" class="form-control" id="' . $id . '" name="' . $id . '" value="" autocomplete="new-password" placeholder="'
            . ($isSet ? _('Saved. Leave empty to keep it.') : '') . '">';
    }

    function ocb_number($id, $value, $min, $max, $unit = '')
    {
        $input = '<input type="number" class="form-control" id="' . $id . '" name="' . $id . '" value="' . (int) $value . '" min="' . $min . '" max="' . $max . '">';
        return $unit === '' ? $input : '<div class="input-group">' . $input . '<span class="input-group-addon input-group-text">' . $unit . '</span></div>';
    }

    function ocb_yesno($id, $value)
    {
        return '<span class="radioset">
			<input type="radio" name="' . $id . '" id="' . $id . 'yes" value="1" ' . ($value ? 'checked' : '') . '><label for="' . $id . 'yes">' . _('Yes') . '</label>
			<input type="radio" name="' . $id . '" id="' . $id . 'no" value="0" ' . ($value ? '' : 'checked') . '><label for="' . $id . 'no">' . _('No') . '</label>
		</span>';
    }

    function ocb_select($id, array $options, $value, $more = '')
    {
        $html = '<select class="form-control" id="' . $id . '" name="' . $id . '" ' . $more . '>';
        foreach ($options as $k => $label) {
            $html .= '<option value="' . ocb_e($k) . '"' . ((string) $k === (string) $value ? ' selected' : '') . '>' . ocb_e($label) . '</option>';
        }
        return $html . '</select>';
    }

    function ocb_textarea($id, $value, $rows = 3, $more = '')
    {
        return '<textarea class="form-control" id="' . $id . '" name="' . $id . '" rows="' . (int) $rows . '" ' . $more . '>' . ocb_e($value) . '</textarea>';
    }

    function ocb_section($title, $text = '')
    {
        return '<div class="section-title" data-for="ocb"><h3>' . $title . '</h3></div>' . ($text !== '' ? '<p class="ocb-note">' . $text . '</p>' : '');
    }
}
