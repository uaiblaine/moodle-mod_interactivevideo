# AU02_SAVE_REPLACES_THE_TEACHERS_XP: a learner's save of an interaction replaces the XP a teacher gave it.
BEGIN {
    $from = q~if (!$replace && $markdone && $overriddenxp !== null) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
