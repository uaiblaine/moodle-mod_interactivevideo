# MLK_AJAX_SKIPS_RULE: the metadata action fetches without asking which URL the caller may have.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $answer = \mod_interactivevideo\local\metadata_lookup::answer($context, $url);~;
    $to = q~        $answer = \mod_interactivevideo\local\metadata_lookup::fetch($url);~;
}
s/\Q$from\E/$to/;
