# AU89_LATER_VISIT_SAVES_NOTHING: An H5P completed without its answers in an earlier visit saves none.
BEGIN {
    $from = q~(!annotation.completed || annotation.answerslogged === false)~;
    $to = q~!annotation.completed~;
}
s/\Q$from\E/$to/;
