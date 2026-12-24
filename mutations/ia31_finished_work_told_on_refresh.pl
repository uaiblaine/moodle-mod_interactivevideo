# IA31_FINISHED_WORK_TOLD_ON_REFRESH: The refresh button tells the listeners while the completed work is still on the page.
BEGIN {
    $from = q~if (annotation.completed && annotation.answerslogged !== false) {
                    $message.remove();~;
    $to = q~if (false) {
                    $message.remove();~;
}
s/\Q$from\E/$to/;
