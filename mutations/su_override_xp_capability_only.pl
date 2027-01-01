# SU_override_xp_capability_only: an XP override asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff($context, 'mod/interactivevideo:editreport');~;
    $to = q~        require_capability('mod/interactivevideo:editreport', $context);~;
}
s/\Q$from\E/$to/;
