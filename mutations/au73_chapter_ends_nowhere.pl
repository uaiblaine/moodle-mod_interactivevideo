# AU73_CHAPTER_ENDS_NOWHERE: the last chapter of a flexbook leads nowhere.
BEGIN {
    $from = q~state.sequence[index + 1] ?? 'endscreen'~;
    $to = q~state.sequence[index + 1]~;
}
s/\Q$from\E/$to/;
