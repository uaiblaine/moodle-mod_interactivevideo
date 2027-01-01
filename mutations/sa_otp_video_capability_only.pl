# SA_otp_video_capability_only: get_vdocipher asks the capability alone for a video that is not the activity's.
# The pattern stops at the next case, so it can only change the action it names.
s/(\n    case 'get_vdocipher':(?:(?!\n    case ').)*?)\\mod_interactivevideo\\local\\coursestaff::require_staff\(\$context, 'mod\/interactivevideo:edit'\)/$1require_capability('mod\/interactivevideo:edit', \$context)/s;
