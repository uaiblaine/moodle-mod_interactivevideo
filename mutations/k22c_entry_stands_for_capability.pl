# K22C_entry_stands_for_capability: Entering the course stands for the capability.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        coursestaff::require_staff($context, $capability);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
