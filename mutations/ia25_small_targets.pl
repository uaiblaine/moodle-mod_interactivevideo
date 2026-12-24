# IA25_SMALL_TARGETS: The marks are as small for a finger as for a mouse.
BEGIN {
    $from = q~    .path-mod-interactivevideo .alternative #interactions-nav li::before,
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
