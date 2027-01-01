# OXE_METADATA_RELAYED_RAW: The player's metadata lookup relays the provider's body uncleaned.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~echo \mod_interactivevideo\local\oembed_html::clean_json_body($answer);~;
    $to = q~echo $answer;~;
}
s/\Q$from\E/$to/;
