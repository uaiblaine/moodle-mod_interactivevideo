# SGI_client_save_of_graded_item: save_progress accepts the client whatever the type.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        self::require_client_writable_type((string) $completioninputs['rows'][$toggledid]->type);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
