# SP13_vdocipher_key_shown: the VdoCipher key is shown on the settings page.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~admin_setting_configpasswordunmask(~;
    $to = q~admin_setting_configtext(~;
}
s/\Q$from\E/$to/;
