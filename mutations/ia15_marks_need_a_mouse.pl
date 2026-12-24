# IA15_MARKS_NEED_A_MOUSE: The report's completion marks are out of the tab order.
BEGIN {
    $from = q~                this.setAttribute('tabindex', '0');
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
