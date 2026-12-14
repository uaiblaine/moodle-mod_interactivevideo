BEGIN {
    $from = q~        $viewed = null;~;
    $to = q~        $viewed = $context->contextlevel == CONTEXT_MODULE ? get_coursemodule_from_id('', $context->instanceid) : null;~;
}
s/\Q$from\E/$to/;
