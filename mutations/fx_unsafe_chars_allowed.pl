# FX_unsafe_chars_allowed: a backslash, whitespace or control character no longer refuses the URL.
s/^[ ]*if \(preg_match\('\/\[\\\\\\\\\\s\\x00-\\x1f\\x7f\]\/', \$url\)\) \{\n[ ]*return false;\n[ ]*\}\n//m;
