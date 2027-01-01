# SW_skip_capability_only: the skip segment service asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff($context, 'mod/interactivevideo:edit');~;
    $to = q~        require_capability('mod/interactivevideo:edit', $context);~;
}
s/\Q$from\E/$to/;
