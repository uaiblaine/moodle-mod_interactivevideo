# IA14_TITLES_NEED_A_MOUSE: The report's titles do not answer the keyboard.
BEGIN {
    $from = q~}).on('keydown keypress', function(e) {~;
    $to = q~}).on('dblclick', function(e) {~;
}
s/\Q$from\E/$to/;
