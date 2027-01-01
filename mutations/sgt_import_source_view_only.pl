# SGT_import_source_view_only: An import reads its source with the view capability.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff($sourcecontext, 'mod/interactivevideo:edit');~;
    $to = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff($sourcecontext, 'mod/interactivevideo:view');~;
}
s/\Q$from\E/$to/;
