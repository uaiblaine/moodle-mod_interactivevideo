# IA04_MARK_OPEN_TO_THE_KEYBOARD: A mark that may not be opened opens without a pointer.
BEGIN {
    $from = q~if ($(this).is('.no-click, .no-pointer-events')) {~;
    $to = q~if ($(this).hasClass('no-click')) {~;
}
s/\Q$from\E/$to/;
