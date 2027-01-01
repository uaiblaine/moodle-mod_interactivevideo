# H_list_carries_every_item: The course list carries every activity's interactions, editable or not.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return \\mod_interactivevideo\\local\\coursestaff::is_staff($cm->context, 'mod/interactivevideo:edit') ? $items : [];~;
    $to = q~        return $items;~;
}
s/\Q$from\E/$to/;
