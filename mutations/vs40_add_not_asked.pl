# VS40_add_not_asked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~coursestaff::require_entry_as_staff($context, 'mod/interactivevideo:addinstance');~;
    $to = q~~;
}
s/\Q$from\E/$to/;
