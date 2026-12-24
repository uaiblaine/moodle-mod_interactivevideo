# AU49_REFERENCES_REWRITTEN_BEHIND_THE_CACHE: an import does not drop the list cached before its references were rewritten.
BEGIN {
    $from = q~                $DB->update_record('interactivevideo_items', $item);
            }
            self::invalidate_items_cache($cm->instance);
~;
    $to = q~                $DB->update_record('interactivevideo_items', $item);
            }
~;
}
s/\Q$from\E/$to/;
