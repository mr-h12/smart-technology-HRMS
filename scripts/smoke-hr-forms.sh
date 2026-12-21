#!/usr/bin/env bash
set -euo pipefail
repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
output="${1:?Pass a directory for the synthetic PDFs}"
image="${HRMS_PDF_IMAGE:-hrms-php-forms}"
form="${HRMS_SMOKE_FORM:-experience-certificate}"
# The case of backend/tests/Smoke/render-hr-form.php's CASES; its PDFs go to <output>/<form>/<case>/, as the goldens are laid out.
case="${HRMS_SMOKE_CASE:-female}"
goldens="${HRMS_SMOKE_GOLDENS:-}"
python=/usr/bin/python3
measure="$repo/scripts/pdf-measure.py"
fonts=
# Phrases hold wording only; PHPUnit checks the gendered wording and the case values on the HTML.
case "$form" in
  # As Poppler extracts the first render: «إضايف» is a correct «إضافي», «االنصراف» a correct «الانصراف».
  overtime-request) fonts='MarkaziText-Bold'
    phrases=('طلب عمل إضايف' 'تاريخ العمل' 'وقت االنصراف' 'مدة العمل اإلضايف' 'سبب العمل اإلضايف' 'التوقيعات' 'المدير المسئول'
      'الموارد البشرية' 'مدير الشركة');;
  # As Poppler extracts the first render: «أويص» is a correct «أوصي», «واإلدارية» a correct «والإدارية».
  advance-request) fonts='MarkaziText-Bold'
    phrases=('طلب سلفة' 'طريقة التسديد' 'من الراتب' 'رأي المدير المسئول' 'أويص بقبول السلفة' 'قسم الشؤون المالية واإلدارية'
      'هل توجد سلفة سابقة' 'توقيع المالية' 'مدير الشركة' 'غير موافق')
    # The salary label per gender as Poppler extracts it; the driver adds the case's figure, or «غير متاح». «راتب الموظف» is a
    # prefix of «راتب الموظفة», so a male hr run also forbids the female label, and a female manager run also forbids the male stem
    # (the hr run of the same request holds it inside the female label, which proves the guard can be found).
    salary_female=('راتب الموظفة') salary_male=('راتب الموظف') other_male=('راتب الموظفة') stem_female=('راتب الموظف');;
  # The payslip is never signed. Phrases are labels as Poppler extracts the first render: «مالحظات» is a correct «ملاحظات», «األسايس» a correct
  # «الأساسي», «اجماىل» a correct «اجمالى» (wording only; PHPUnit checks the notes and the figures).
  payslip) fonts='MarkaziText-Bold'
    phrases=('راتب شهر' 'اسم الشركة' 'سمارت تكنولوجى' 'المتكاملة' 'الرقم القومى' 'البنود' 'مالحظات' 'الراتب األسايس' 'اجماىل الراتب' 'تأخير' 'توقيع');;
  # The combined payslip PDF: no phrases here, the bundle block below checks the page count and each page's own serial.
  payslip-bundle) fonts='MarkaziText-Bold'; phrases=();;
  # Written as Poppler extracts a correct page: it reverses some of Markazi's two-letter ligatures.
  leave-request) fonts='MarkaziText-Bold|Carlito-Bold'; phrases=('نموذج طلب إجازة' 'برجاء من سيادتكم' 'توقيع مدير الشركة' 'توقيع الموارد البشرية' 'Smart Technology');;
  # «أدىن»: Poppler extracts Markazi's «نى» ligature of a correct «أدنى» in this order.
  experience-certificate) fonts='MarkaziText-Bold'; phrases=('شهـــادة خبرة' 'هذه الشهادة مقدمة من شركة' 'دون أدىن مسئولية من الشركة' 'مدير الشركة');;
  *) printf 'Unknown form: %s\n' "$form" >&2; exit 1;;
esac
for tool in pdftotext pdfinfo pdffonts; do command -v "$tool" >/dev/null || { echo "Install Poppler: no $tool on PATH." >&2; exit 1; }; done
[[ -z "$goldens" || -d "$goldens" ]] || { echo "No goldens folder: $goldens" >&2; exit 1; }
[[ -z "$goldens" ]] || "$python" -c 'import PIL' || { echo "$python needs Pillow for the pixel compare." >&2; exit 1; }
suffix=hrms-render-smoke-$$
net=$suffix-net
db=$suffix-db
redis=$suffix-redis
app=$suffix-app
docker network create --internal "$net" >/dev/null
trap 'docker rm -f "$app" "$db" "$redis" >/dev/null 2>&1 || true; docker network rm "$net" >/dev/null 2>&1 || true' EXIT
docker run -d --rm --pull=never --name "$db" --network "$net" --network-alias postgres --tmpfs /var/lib/postgresql/data -e POSTGRES_DB=hrms_test -e POSTGRES_USER=hrms -e POSTGRES_PASSWORD=local-test-only postgres:17.5-bookworm >/dev/null
docker run -d --rm --pull=never --name "$redis" --network "$net" --network-alias redis redis:7.4-alpine redis-server --requirepass local-test-only >/dev/null
docker run -d --rm --pull=never --name "$app" --network "$net" -v "$repo/backend:/var/www/html" --tmpfs /var/www/html/storage/app/private -w /var/www/html -e APP_KEY="base64:$(openssl rand -base64 32)" -e DB_HOST=postgres -e DB_DATABASE=hrms_test -e DB_USERNAME=hrms -e DB_PASSWORD=local-test-only -e CACHE_STORE=array -e HRMS_SMOKE_FORM="$form" -e HRMS_SMOKE_CASE="$case" -e HRMS_SMOKE_TODAY="${HRMS_SMOKE_TODAY:-}" -e REDIS_HOST=redis -e REDIS_PASSWORD=local-test-only "$image" sleep 600 >/dev/null
for n in {1..20}; do if docker exec "$db" pg_isready -h 127.0.0.1 -U hrms -d hrms_test >/dev/null 2>&1; then break; fi; sleep 1; done
docker exec "$app" php artisan migrate --force -q
# Whether the case has an approved twin comes from its CASES entry, so a wrong goldens folder fails instead of skipping the compare.
twin=no
[[ -z "$goldens" ]] || twin=$(docker exec "$app" php tests/Smoke/render-hr-form.php twin)
# The advance's salary array: required on the hr run, each phrase forbidden on the manager run of the same request.
salary=() other=() stem=()
if [[ "$form" == advance-request ]]; then
  read -r gender figure <<< "$(docker exec "$app" php tests/Smoke/render-hr-form.php salary)"
  if [[ "$gender" == female ]]; then salary=("${salary_female[@]}" "$figure") stem=("${stem_female[@]}"); else salary=("${salary_male[@]}" "$figure") other=("${other_male[@]}"); fi
  echo "Case $case: gender $gender, salary text $figure"
fi

# Text as one string with no whitespace, no direction marks, and presentation forms folded by NFKC; no letter is mapped.
flat() { "$python" -c 'import re, sys, unicodedata; print(re.sub("[\\s\u200b-\u200f\u202a-\u202e\u2066-\u2069]", "", unicodedata.normalize("NFKC", sys.stdin.read())))'; }
fail() { printf '%s\n' "$1" >&2; exit 1; }

# The combined payslip PDF: one page per row, each with its own serial in order, through the real renderer; reports the render seconds.
if [[ "$form" == payslip-bundle ]]; then
  n=$(docker exec "$app" php tests/Smoke/render-hr-form.php rows)
  dir="$output/$form/$case"; mkdir -p "$dir"
  docker exec "$app" php tests/Smoke/render-hr-form.php bundle > "$dir/bundle.pdf" 2> "$dir/render.txt" || fail "Bundle render failed: $(cat "$dir/render.txt")"
  [[ "$(pdfinfo "$dir/bundle.pdf" | sed -n 's/^Pages: *//p')" == "$n" ]] || fail "Not $n pages: $(pdfinfo "$dir/bundle.pdf" | grep Pages)"
  for ((i = 1; i <= n; i++)); do
    page=$(pdftotext -f "$i" -l "$i" -enc UTF-8 "$dir/bundle.pdf" - | flat)
    [[ "$page" =~ (الرقمالمسلسل${i}([^0-9]|$))|((^|[^0-9])${i}الرقمالمسلسل) ]] || fail "Page $i does not carry its own serial"
  done
  echo "$form/$case: $n pages, serial 1..$n in order, $(cat "$dir/render.txt")"
  exit 0
fi
# Checks one PDF: one A4 page, the form's fonts embedded, the title, the phrases, then the golden twin or the layout rules.
# The fourth argument, the run, adds the salary array: required on hr, forbidden on manager.
verify() {
  local pdf="$1" rel="$2" serial="$3" run="$4" text haystack phrase title list report present=() absent=()
  case "$run" in
    hr) present=(${salary[@]+"${salary[@]}"} ${stem[@]+"${stem[@]}"}) absent=(${other[@]+"${other[@]}"});;
    manager) absent=(${salary[@]+"${salary[@]}"} ${stem[@]+"${stem[@]}"} 'Synthetic finance remarks');;
  esac
  [[ "$(pdfinfo "$pdf" | sed -n 's/^Pages: *//p')" == 1 ]] || fail "Not one page: $pdf"
  pdfinfo "$pdf" | grep -Eq '^Page size: +595\.92 x 841\.92 pts' || fail "Not A4: $pdf"
  if [[ -n "$fonts" ]]; then
    list=$(pdffonts "$pdf" | tail -n +3)
    if [[ -z "$list" ]] || awk -v ok="^([A-Z]{6}\\\\+)?($fonts)\$" '{ if ($1 !~ ok || $(NF-4) != "yes") bad = 1 } END { exit !bad }' <<< "$list"; then
      fail "$(printf 'Unexpected fonts in %s:\n%s' "$pdf" "$list")"
    fi
  fi
  title=$(pdfinfo -enc UTF-8 "$pdf" | sed -n 's/^Title: *//p')
  [[ "$title" != index.html && "$title" == *"الرقم المسلسل $serial" ]] || fail "Unexpected PDF title in $pdf: $title"
  text=$(pdftotext -enc UTF-8 "$pdf" -)
  haystack=$(flat <<< "$text")
  # The date in either reading direction (the forms on pdf.page type it with spaces around the slashes), never ISO.
  if ! grep -Eq '[0-9]{2}/[0-9]{2}/[0-9]{4}|[0-9]{4}/[0-9]{2}/[0-9]{2}' <<< "$haystack" || grep -Eq '[0-9]{4}-[0-9]{2}-[0-9]{2}' <<< "$text"; then
    fail "Unexpected date format in $pdf"
  fi
  for phrase in "${phrases[@]}" ${present[@]+"${present[@]}"}; do
    grep -Fq -- "$(flat <<< "$phrase")" <<< "$haystack" || fail "Expected text missing from $pdf: $phrase"
  done
  for phrase in ${absent[@]+"${absent[@]}"}; do
    ! grep -Fq -- "$(flat <<< "$phrase")" <<< "$haystack" || fail "Unexpected text in $pdf: $phrase"
  done
  case "$run" in
    hr) echo "$rel: salary array found: ${salary[@]+"${salary[*]}"}";;
    manager) echo "$rel: salary array absent: ${salary[@]+"${salary[*]}"}";;
  esac
  if [[ "$twin" == yes ]]; then
    [[ -f "$goldens/$rel" ]] || fail "Approved twin missing: $goldens/$rel"
    report="${pdf%.pdf}-compare"
    mkdir -p "$report"
    if ! "$python" "$measure" compare "$goldens/$rel" "$pdf" --out "$report" > "$report/report.txt" || grep -q 'RASTER  not run' "$report/report.txt"; then
      fail "$(printf 'Differs from its approved twin %s:\n%s' "$goldens/$rel" "$(cat "$report/report.txt")")"
    fi
    echo "$rel: $(tail -1 "$report/report.txt")"
  elif [[ -n "$fonts" ]]; then
    "$python" "$measure" check "$form" "$pdf" > "${pdf%.pdf}-check.txt" || fail "$(cat "${pdf%.pdf}-check.txt")"
    echo "$rel: ${goldens:+no approved twin; }$(tail -1 "${pdf%.pdf}-check.txt")"
  fi
}

# A run renders unsigned, then signed for the forms that are signed, into <form>/<case>[/<run>]/.
for run in $(docker exec "$app" php tests/Smoke/render-hr-form.php runs); do
  rel="$form/$case"; [[ "$run" == . ]] || rel="$rel/$run"
  dir="$output/$rel"; mkdir -p "$dir"
  unsigned=$(docker exec -e HRMS_SMOKE_RUN="$run" "$app" php tests/Smoke/render-hr-form.php setup)
  docker exec "$app" php artisan queue:work redis --queue=pdf --once --tries=3 -v
  docker exec "$app" php tests/Smoke/render-hr-form.php export "$unsigned" > "$dir/unsigned.pdf"
  serial=$(docker exec "$db" psql -U hrms -d hrms_test -tAc "select serial_number from hr_form_exports where id = '$unsigned'")
  stages=(unsigned)
  if [[ "$form" != advance-request && "$form" != overtime-request && "$form" != payslip ]]; then
    signed=$(docker exec -e HRMS_SMOKE_RUN="$run" "$app" php tests/Smoke/render-hr-form.php approve "$unsigned")
    docker exec "$app" php artisan queue:work redis --queue=pdf --once --tries=3 -v
    docker exec "$app" php tests/Smoke/render-hr-form.php export "$signed" > "$dir/signed.pdf"
    stages+=(signed)
  fi
  for stage in "${stages[@]}"; do verify "$dir/$stage.pdf" "$rel/$stage.pdf" "$serial" "$run"; done
done
[[ -n "$goldens" ]] || echo 'No golden compare: HRMS_SMOKE_GOLDENS is not set.'
echo 'Page count, page size, fonts, title, phrases and layout verified.'
docker exec "$db" psql -U hrms -d hrms_test -c 'select stage, serial_number, status, size_bytes from hr_form_exports order by serial_number, stage;'
