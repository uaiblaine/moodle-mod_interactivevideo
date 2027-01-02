# R07_unlistable_package_unpacked: a package whose directory cannot be listed counts as holding nothing.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~throw new \moodle_exception('importnotapackage', 'mod_interactivevideo');
        }
        $count = 0;~;
    $to = q~$entries = [];
        }
        $count = 0;~;
}
s/\Q$from\E/$to/;
