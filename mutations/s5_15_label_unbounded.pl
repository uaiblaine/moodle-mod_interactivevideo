# S515_label_unbounded.
BEGIN {
    $from = q~clean_param(\core_text::substr($label, 0, 255), PARAM_TEXT)~;
    $to = q~clean_param($label, PARAM_TEXT)~;
}
s/\Q$from\E/$to/;
