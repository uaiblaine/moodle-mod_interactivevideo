# PHG_copy_in_server_mode: Copy is offered in server mode, where it copies one page.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~(!serverMode && button.extend === 'copyHtml5')~;
    $to0 = q~(button.extend === 'copyHtml5')~;
}
s/\Q$from0\E/$to0/;
