# IA01_JQUERY_TOOLTIP: A handler of the player calls the jQuery tooltip again.
BEGIN {
    $from = q~                BsPlugin.hideTooltips($(this));
                // Pause~;
    $to = q~                $(this).tooltip('hide');
                // Pause~;
}
s/\Q$from\E/$to/;
