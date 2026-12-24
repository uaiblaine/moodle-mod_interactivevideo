# AU90_LATER_BOOK_VISIT_SAVES_NOTHING: A content bank page completed without its answers in an earlier visit saves none.
BEGIN {
    $from = q~(!annotation.completed || annotation.answerslogged === false)~;
    $to = q~!annotation.completed~;
}
s/\Q$from\E/$to/;
