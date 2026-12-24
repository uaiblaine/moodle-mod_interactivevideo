# IA30_FINISHED_WORK_TOLD_ON_THE_NEXT: The next interaction closes a completed one while its work is still on the page.
BEGIN {
    $from = q~if (annotation?.completed && annotation.answerslogged !== false) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
