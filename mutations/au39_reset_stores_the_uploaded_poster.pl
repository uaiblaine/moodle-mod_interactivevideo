# AU39_RESET_STORES_THE_UPLOADED_POSTER: the bulk reset stores the uploaded poster's address.
BEGIN {
    $from = q~                    $DB->update_record('interactivevideo', $cmdata);
~;
    $to = q~                    $cmdata->posterimage = moodle_url::make_pluginfile_url($cm->context->id, 'mod_interactivevideo',
                        'posterimage', 0, '/', 'own.png')->out();
                    $DB->update_record('interactivevideo', $cmdata);
~;
}
s/\Q$from\E/$to/;
