# IA26_BADGE_DARK_ON_DARK: The secondary badge is dark on dark in dark mode.
BEGIN {
    $from = q~    --ivsecondary-text: #fff;
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
