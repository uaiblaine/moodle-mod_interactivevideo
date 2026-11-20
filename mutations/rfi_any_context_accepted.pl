# RFI_any_context_accepted: A caller may decide the report's user fields in any context.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~        if ((int) $context->contextlevel !== CONTEXT_MODULE) {~;
    $to0 = q~        if (false) {~;
}
s/\Q$from0\E/$to0/;
