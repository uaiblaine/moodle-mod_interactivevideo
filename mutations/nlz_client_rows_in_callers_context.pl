# NLZ_client_rows_in_callers_context: The client-side report selects the identity fields the caller's context allows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$builder->user_fields($modulecontext)~;
    $to = q~$builder->user_fields($context)~;
}
s/\Q$from\E/$to/;
