# IA18_MENU_ON_A_WRAPPER: The speed menu opens from a wrapper, not from its button.
BEGIN {
    $from = q~            data{{bs}}-toggle="dropdown"
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
