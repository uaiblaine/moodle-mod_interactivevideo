# H_list_carries_every_item: The course list carries every activity's interactions, editable or not.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return has_capability('mod/interactivevideo:edit', $cm->context) ? $items : [];~;
    $to = q~        return $items;~;
}
s/\Q$from\E/$to/;
