# SGL_graded_item_unchecked: record_graded_completion takes any interaction id, another activity's included.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $completioninputs = self::require_gradable_item($instanceid, $toggledid);
        $type = (string) $completioninputs['rows'][$toggledid]->type;~;
    $to = q~        $completioninputs = self::get_completion_inputs($instanceid);
        $type = (string) ($completioninputs['rows'][$toggledid]->type ?? 'testgraded');~;
}
s/\Q$from\E/$to/;
