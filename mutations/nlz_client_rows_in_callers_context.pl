# NLZ_client_rows_in_callers_context: The client-side rows are built in the context the caller hands in.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~(int) $interactivevideo, null, $modulecontext)~;
    $to = q~(int) $interactivevideo, null, $context)~;
}
s/\Q$from\E/$to/;
