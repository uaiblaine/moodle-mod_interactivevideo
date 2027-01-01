# SU_render_edit_mode_capability_only: an interaction is rendered in edit mode by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            && \\mod_interactivevideo\\local\\coursestaff::is_staff($context, 'mod/interactivevideo:edit');~;
    $to = q~            && has_capability('mod/interactivevideo:edit', $context);~;
}
s/\Q$from\E/$to/;
