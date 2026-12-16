# PGA_ws_no_capability: The report page service asks no capability.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \mod_interactivevideo\local\coursestaff::require_staff($context, 'mod/interactivevideo:viewreport');
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
