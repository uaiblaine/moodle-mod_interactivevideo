# RFJ_client_rows_in_callers_context: The client-side rows are built in the context the caller hands in.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~            \context_module::instance($cm->id)
        );~;
    $to0 = q~            $context
        );~;
}
s/\Q$from0\E/$to0/;
