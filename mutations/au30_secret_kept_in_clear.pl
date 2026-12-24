# AU30_SECRET_KEPT_IN_CLEAR: the setting keeps the secret in clear.
BEGIN {
    $from = q~new admin_setting_encryptedpassword(
    'mod_interactivevideo/auth_vdocipher',
    get_string('auth_tool', 'mod_interactivevideo', 'VdoCipher'),
    get_string('auth_tool_desc', 'mod_interactivevideo', 'VdoCipher')
~;
    $to = q~new admin_setting_configpasswordunmask(
    'mod_interactivevideo/auth_vdocipher',
    get_string('auth_tool', 'mod_interactivevideo', 'VdoCipher'),
    get_string('auth_tool_desc', 'mod_interactivevideo', 'VdoCipher'),
    ''
~;
}
s/\Q$from\E/$to/;
