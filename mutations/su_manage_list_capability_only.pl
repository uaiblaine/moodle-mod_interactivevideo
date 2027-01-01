# SU_manage_list_capability_only: the manage list carries the interactions by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\\mod_interactivevideo\\local\\coursestaff::is_staff($cm->context, 'mod/interactivevideo:edit') ? $items : [];~;
    $to = q~has_capability('mod/interactivevideo:edit', $cm->context) ? $items : [];~;
}
s/\Q$from\E/$to/;
