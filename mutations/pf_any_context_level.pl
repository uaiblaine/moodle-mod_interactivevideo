# PF_ANY_CONTEXT_LEVEL: a context that is neither a course nor a module is served as if it were the activity.
BEGIN {
    $from = q~        if ($context->contextlevel != CONTEXT_MODULE || empty($cm)) {~;
    $to = q~        if (false) {~;
}
s/\Q$from\E/$to/;
