# IA08_ESCAPE_LEFT_TO_CORE: Escape destroys the popup past its close button.
BEGIN {
    $from = q~if (e.key === 'Escape') {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
