# SU_target_user_capability_only: resolve_target_userid() asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (\\mod_interactivevideo\\local\\coursestaff::is_staff($context, $capability)) {~;
    $to = q~        if (has_capability($capability, $context)) {~;
}
s/\Q$from\E/$to/;
