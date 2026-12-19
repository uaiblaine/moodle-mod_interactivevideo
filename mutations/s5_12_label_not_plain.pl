# S512_label_not_plain.
BEGIN {
    $from = q~$label = trim(strip_tags($label));~;
    $to = q~$label = trim($label);~;
}
s/\Q$from\E/$to/;
