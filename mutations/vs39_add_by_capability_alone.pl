# VS39_add_by_capability_alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance');~;
    $to = q~require_capability('mod/interactivevideo:addinstance', $context);~;
}
s/\Q$from\E/$to/;
