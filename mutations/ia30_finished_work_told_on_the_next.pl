# IA30_FINISHED_WORK_TOLD_ON_THE_NEXT: The next interaction closes a completed one while its work is still on the page.
BEGIN {
    $from = q~if (releventAnnotations.find(x => x.id == id)?.completed) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
