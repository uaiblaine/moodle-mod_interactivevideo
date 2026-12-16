# VS04_edit_by_capability_alone: the editing door asks the capability without the staff rule.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~coursestaff::require_staff($context, 'mod/interactivevideo:edit');~;
    $to = q~require_capability('mod/interactivevideo:edit', $context);~;
}
s/\Q$from\E/$to/;
