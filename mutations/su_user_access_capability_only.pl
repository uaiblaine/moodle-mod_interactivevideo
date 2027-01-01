# SU_user_access_capability_only: another user's data is reached by the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff($context, $capability);~;
    $to = q~        require_capability($capability, $context);~;
}
s/\Q$from\E/$to/;
