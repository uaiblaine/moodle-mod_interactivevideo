# IA11_UNMARK_REFUSAL_IGNORED: The deletion goes on after a refused un-mark.
BEGIN {
    $from = q~'mark-undone', 'automatic', {}, false) === false) {~;
    $to = q~'mark-undone', 'automatic', {}, false) === null) {~;
}
s/\Q$from\E/$to/;
