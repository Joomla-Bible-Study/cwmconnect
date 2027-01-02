#!/bin/zsh
# Run the regression set and the install checks on one test site, one line per script.
# Usage: build/e2e/regress.sh <site-id>
s=$1
[[ -n $s ]] || { echo "usage: build/e2e/regress.sh <site-id>"; exit 2; }
cd "${0:A:h}"
role=$(grep -E "^builder\.$s\.role[[:space:]]*=" ../../build.properties | head -1 | cut -d= -f2- | tr -d '[:space:]')
[[ $role == test ]] || { echo "$s is not a test site (builder.$s.role = test); refusing to run."; exit 1; }
for h in visibility_e2e portal_e2e privacy_e2e smart_search_e2e pdf_download_e2e member_access_e2e deleted_account_e2e requests_e2e access_code_e2e privacy_export_e2e invitations_e2e enquiry_e2e tables_e2e profile_urls_e2e pc_fields_e2e profile_fields_e2e directory_groups_e2e household_page_e2e directory_cards_e2e map_e2e geocode_accuracy_e2e map_locations_e2e row_access_e2e admin_permissions_e2e admin_ownership_e2e reports_export_e2e admin_list_filters_e2e admin_list_paging_e2e photo_access_e2e feed_access_e2e dispatcher_wall_e2e member_pdf_cover_e2e pdf_index_e2e pdf_cache_e2e pc_sharing_e2e dashboard_e2e pc_options_e2e; do
  printf '%s %s: ' $s $h
  python3 $h.py $s 2>&1 | grep -E "FAIL|passed|Traceback|Error:|refusing" | tail -4 | tr '\n' ' '
  echo
done
cd ../..
printf '%s smoke: %s ok ' $s "$(build/install-check/smoke.sh $s 2>&1 | grep -cE '^[[:space:]]+ok[[:space:]]')"
build/install-check/smoke.sh $s 2>&1 | grep -E "FAIL" | head -3
echo
printf '%s db-check: ' $s
build/install-check/db-check.sh $s 2>&1 | grep -E "FAIL" | head -3
echo done
