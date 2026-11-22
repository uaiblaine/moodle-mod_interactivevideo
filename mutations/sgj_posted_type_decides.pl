# SGJ_posted_type_decides: save_progress asks about the posted annotationtype instead of the stored type.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$storedtype = (string) $completioninputs['rows'][$toggledid]->type;~;
    $to = q~$storedtype = (string) $type;~;
}
s/\Q$from\E/$to/;
