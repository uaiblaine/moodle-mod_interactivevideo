# L_restore_keeps_foreign_ids: Keep an id the target course cannot reach, as the restore used to.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            return (int) $data->contentid;
        }
        return null;
~;
    $to = q~            return (int) $data->contentid;
        }
        return (int) $data->contentid;
~;
}
s/\Q$from\E/$to/;
