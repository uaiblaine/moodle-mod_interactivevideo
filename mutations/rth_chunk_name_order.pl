# RTH_chunk_name_order: the chunks follow the names, which a user id cursor cannot key.
BEGIN {
    $from = q~AND u.id > :exafterid ORDER BY u.id~;
    $to = q~AND u.id > :exafterid ORDER BY u.lastname, u.id~;
}
s/\Q$from\E/$to/;
