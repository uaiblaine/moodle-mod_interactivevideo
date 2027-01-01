# NLC_posted_label_resyncs: The peer-work score follows the posted label.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$storedtype = (string) ($completioninputs['rows'][$toggledid]->type ?? '');~;
    $to = q~$storedtype = $type;~;
}
s/\Q$from\E/$to/;
