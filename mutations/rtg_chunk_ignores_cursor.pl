# RTG_chunk_ignores_cursor: every chunk starts from the first learner again.
BEGIN {
    $from = q~AND u.id > :exafterid ORDER BY u.id~;
    $to = q~AND (u.id > :exafterid OR 1 = 1) ORDER BY u.id~;
}
s/\Q$from\E/$to/;
