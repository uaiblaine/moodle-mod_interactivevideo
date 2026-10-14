# SGJ_posted_type_decides: save_progress asks about the posted annotationtype instead of the stored type.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~self::require_client_writable_type((string) $completioninputs['rows'][$toggledid]->type);~;
    $to = q~self::require_client_writable_type((string) $type);~;
}
s/\Q$from\E/$to/;
