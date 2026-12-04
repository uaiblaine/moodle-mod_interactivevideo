# ST10_settings_form_capability_only: The course settings form asks manage alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff(
            $this->get_context_for_dynamic_submission(),
            'mod/interactivevideo:manage'
        );
~;
    $to = q~        require_capability('mod/interactivevideo:manage', $this->get_context_for_dynamic_submission());
~;
}
s/\Q$from\E/$to/;
