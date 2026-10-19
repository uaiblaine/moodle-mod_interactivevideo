# PC_export_any_owner: a user's export carries another teacher's export.
BEGIN {
    $from = q~                AND f.userid = :userid AND f.filename <> '.'~;
    $to = q~                AND f.userid <> :userid AND f.filename <> '.'~;
}
s/\Q$from\E/$to/;
