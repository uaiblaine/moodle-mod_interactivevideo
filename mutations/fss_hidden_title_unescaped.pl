# FSS_hidden_title_unescaped: The hidden title is printed into its textarea unescaped.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~s(\mod_interactivevideo\local\sink_text::plain_name($moduleinstance->name))~;
    $to = q~format_string($moduleinstance->name)~;
}
s/\Q$from\E/$to/;
