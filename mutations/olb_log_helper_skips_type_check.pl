# olb_log_helper_skips_type_check: The log helper forgets the server-graded and unknown-type refusals.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        static::require_client_writable_type($type);
        if (static::is_log_owned_type~;
    $to = q~        if (static::is_log_owned_type~;
}
s/\Q$from\E/$to/;
