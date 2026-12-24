# AU53_RUNNING_SYNC_TAKEN_FOR_THE_NEW_ONE: the task of a grade sync does not say when the maximum changed.
BEGIN {
    $from = q~            'changed' => \core\di::get(\core\clock::class)->time(),
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
