# IA24_CLOSED_PANEL_IN_TAB_ORDER: The closed chapter panel keeps its buttons in the tab order.
BEGIN {
    $from = q~    visibility: hidden;
    transition: left~;
    $to = q~    transition: left~;
}
s/\Q$from\E/$to/;
