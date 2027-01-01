# SP08_oembed_action_raw: the iframe editor's lookup relays the provider's answer as it came.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\mod_interactivevideo\local\oembed_html::clean_response($response)~;
    $to = q~$response~;
}
s/\Q$from\E/$to/;
