# PGA_ws_no_capability: The page service answers without mod/interactivevideo:viewreport.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff($context, 'mod/interactivevideo:viewreport');
~;
    $to0 = q~~;
}
s/\Q$from0\E/$to0/;
