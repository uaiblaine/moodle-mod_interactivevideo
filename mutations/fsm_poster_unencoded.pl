# FSM_poster_unencoded: view.php hands the start screen the poster without the CSS encoding.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\mod_interactivevideo\local\sink_text::css_url(
    clean_param($moduleinstance->posterimage ?? '', PARAM_URL)
);~;
    $to = q~clean_param($moduleinstance->posterimage ?? '', PARAM_URL);~;
}
s/\Q$from\E/$to/;
