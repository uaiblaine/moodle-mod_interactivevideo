# IA29_FINISHED_WORK_TOLD_ON_CLOSE: The close button tells the listeners while the completed work is still on the page.
BEGIN {
    $from = q~if (annotation.completed && annotation.answerslogged !== false) {
            // First~;
    $to = q~if (false) {
            // First~;
}
s/\Q$from\E/$to/;
