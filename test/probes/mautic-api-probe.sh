#!/usr/bin/env bash
# Sondes de l'API REST v1 de Mautic 7.2.1 pour dolimautic. Banc local UNIQUEMENT.
# Usage : set -a; . ~/Docker/Dolibarr/dolimautic/.env; set +a; bash mautic-api-probe.sh
set -uo pipefail
: "${MAUTIC_URL:=http://localhost:8909}"
: "${MAUTIC_OAUTH_CLIENT_ID:?MAUTIC_OAUTH_CLIENT_ID manquant}"
: "${MAUTIC_OAUTH_CLIENT_SECRET:?MAUTIC_OAUTH_CLIENT_SECRET manquant}"
case "$MAUTIC_URL" in http://localhost:*|http://127.0.0.1:*) ;; *) echo "Refus : sondes réservées au Mautic local du banc"; exit 2;; esac
OUT="$(cd "$(dirname "$0")" && pwd)/out"; mkdir -p "$OUT"
RUN="probe$(date +%s)"; pass=0; fail=0; created=()
check() { if [ "$2" = "1" ]; then echo "OK  $1"; pass=$((pass+1)); else echo "KO  $1"; fail=$((fail+1)); fi; }

tok() { curl -s -o "$OUT/p0-token.json" -w '%{http_code}' -X POST "$MAUTIC_URL/oauth/v2/token" --data-urlencode grant_type=client_credentials \
	--data-urlencode "client_id=$MAUTIC_OAUTH_CLIENT_ID" --data-urlencode "client_secret=$1"; }
c=$(tok "$MAUTIC_OAUTH_CLIENT_SECRET"); TOKEN=$(jq -r '.access_token // empty' "$OUT/p0-token.json"); TTL=$(jq -r '.expires_in // 0' "$OUT/p0-token.json")
check "P0 jeton client_credentials ($c, durée ${TTL} s)" "$([ "$c" = 200 ] && [ -n "$TOKEN" ] && [ "$TTL" -ge 600 ] && echo 1)"
c=$(curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bearer $TOKEN" "$MAUTIC_URL/api/segments?limit=1"); check "P0 appel API avec le jeton ($c)" "$([ "$c" = 200 ] && echo 1)"
c=$(curl -s -o /dev/null -w '%{http_code}' -H "Authorization: Bearer ${TOKEN}x" "$MAUTIC_URL/api/segments?limit=1"); check "P0 jeton altéré refusé ($c)" "$([ "$c" = 401 ] && echo 1)"
c=$(tok faux); check "P0 secret faux refusé ($c)" "$([ "$c" = 400 ] || [ "$c" = 401 ] && echo 1)"
cp "$OUT/p0-token.json" "$OUT/p0-bad-secret.json"
c=$(tok "$MAUTIC_OAUTH_CLIENT_SECRET"); TOKEN=$(jq -r '.access_token // empty' "$OUT/p0-token.json")
jq 'del(.access_token)' "$OUT/p0-token.json" > "$OUT/p0-token-shape.json"; rm -f "$OUT/p0-token.json"
if [ -n "$TOKEN" ]; then AUTH=(-H "Authorization: Bearer $TOKEN"); else
	echo "R-P0 : sondes suivantes en HTTP Basic"; AUTH=(-u "${MAUTIC_API_USER:?}:${MAUTIC_API_PASSWORD:?}"); fi

api() {
	local m="$1" p="$2" d="${3:-}"
	local args=(-s -o "$OUT/last.json" -w '%{http_code}' "${AUTH[@]}" -X "$m" -H 'Accept: application/json')
	[ -n "$d" ] && args+=(-H 'Content-Type: application/json' --data "$d")
	curl "${args[@]}" "$MAUTIC_URL/api/$p"
}
keep() { cp "$OUT/last.json" "$OUT/$1.json"; }
j() { jq -r "$1" "$OUT/last.json"; }

# P1
c=$(api GET 'segments?limit=1'); check "P1 accès authentifié ($c)" "$([ "$c" = 200 ] && echo 1)"
c=$(curl -s -o /dev/null -w '%{http_code}' "$MAUTIC_URL/api/segments?limit=1"); check "P1 sans authentification refusé ($c)" "$([ "$c" = 401 ] && echo 1)"
# P2
c=$(api GET 'segments?limit=100'); keep p2-segments; SEG=$(j '[.lists[]|select(.alias=="2026inscrits")][0].id')
check "P2 segments (total $(j .total), alias 2026inscrits = id $SEG)" "$([ "$(j .total)" -ge 6 ] && echo 1)"
# P7 préparation
c=$(api POST 'contacts/new' "{\"email\":\"$RUN-old@example.test\",\"firstname\":\"Old\"}"); OLD=$(j .contact.id); created+=("$OLD")
sleep 2; T0=$(date -u '+%Y-%m-%d %H:%M:%S'); sleep 1
# P3
c=$(api POST 'contacts/batch/new' "[{\"email\":\"$RUN-a@example.test\",\"firstname\":\"A\",\"lastname\":\"Zoé O'Brien\"}]"); keep p3-new-1
A=$(j '.contacts[0].id'); created+=("$A"); check "P3 création (${c}, statut $(j '.statusCodes[0]'))" "$([ "$(j '.statusCodes[0]')" = 201 ] && echo 1)"
UP=$(echo "$RUN-A@EXAMPLE.test" | tr '[:lower:]' '[:upper:]')
c=$(api POST 'contacts/batch/new' "[{\"email\":\"$UP\",\"firstname\":\"A2\"}]"); keep p3-new-2
check "P3 rattachement par adresse, casse ignorée (statut $(j '.statusCodes[0]'), id $(j '.contacts[0].id') = $A)" "$([ "$(j '.contacts[0].id')" = "$A" ] && [ "$(j '.statusCodes[0]')" = 200 ] && echo 1)"
c=$(api POST 'contacts/batch/new' "[{\"email\":\"$RUN-a@example.test\",\"firstname\":\"\",\"overwriteWithBlank\":true}]"); keep p3-new-3
c=$(api GET "contacts/$A"); keep p3-contact-after-blank; check "P3 overwriteWithBlank vide le prénom ('$(j '.contact.fields.all.firstname')')" "$([ -z "$(j '.contact.fields.all.firstname // empty')" ] && echo 1)"
c=$(api POST 'contacts/batch/new' "[{\"email\":\"$RUN-ok@example.test\"},{\"email\":\"pas-une-adresse\"}]"); keep p3-new-partial
created+=("$(j '.contacts[0].id')"); check "P3 refus partiel (statuts $(j '[.statusCodes[]]|join(",")'))" "$([ "$(j '.statusCodes[0]')" = 201 ] && echo 1)"
# P4
c=$(api PATCH 'contacts/batch/edit' "[{\"id\":$A,\"email\":\"$RUN-a2@example.test\"},{\"id\":99999999,\"email\":\"$RUN-x@example.test\"}]"); keep p4-edit
check "P4 édition par id ($c ; statuts $(j '[.statusCodes[]]|join(",")'), email $(j '.contacts[0].fields.all.email // .contacts[0].email'))" "$([ "$(j '.contacts[0].id')" = "$A" ] && [ "$(j '.statusCodes[1]')" = 404 ] && echo 1)"
# P5
c=$(api POST "segments/$SEG/contacts/add" "{\"ids\":[$A]}"); keep p5-add; check "P5 ajout en lot ($c)" "$([ "$c" = 200 ] && echo 1)"
c=$(api GET "contacts/$A/segments"); keep p5-contact-segments; check "P5 segments du contact contient $SEG" "$(j ".lists|has(\"$SEG\")" | grep -q true && echo 1)"
c=$(api POST "segments/$SEG/contact/$A/remove"); keep p5-remove; check "P5 retrait ($c, success $(j .success))" "$([ "$c" = 200 ] && echo 1)"
# P6
c=$(api POST 'contacts/new' "{\"email\":\"$RUN-unsub@example.test\"}"); U=$(j .contact.id); created+=("$U")
c=$(api POST 'contacts/new' "{\"email\":\"$RUN-bounce@example.test\"}"); B=$(j .contact.id); created+=("$B")
c=$(api POST "contacts/$U/dnc/email/add" '{"reason":1,"comments":"sonde"}'); keep p6-dnc-add-1
c=$(api POST "contacts/$B/dnc/email/add" '{"reason":2,"comments":"sonde"}'); keep p6-dnc-add-2
sleep 1
DF=$(jq -rn --arg d "$T0" '$d|@uri')
# R11 : requête exacte du client
Q="filters%5BincludeEvents%5D%5B0%5D=lead.donotcontact&filters%5BdateFrom%5D=$DF&order%5B0%5D=timestamp&order%5B1%5D=ASC&page=1&limit=1"
c=$(api GET "contacts/activity?$Q"); keep p6-activity-client-query
check "P6 requête client page=1&limit=1 ($c, total $(j '.total'), page $(j '.page'), événements $(j '.events|length'))" "$([ "$c" = 200 ] && [ "$(j '.total // empty')" -ge 2 ] && [ "$(j '.events|length')" = 1 ] && echo 1)"
c=$(api GET "contacts/activity?${Q/limit=1/limit=100}"); keep p6-activity
check "P6 flux complet ($c, $(j '.events|length') événements, total $(j '.total'))" "$([ "$c" = 200 ] && [ "$(j '.events|length')" -ge 2 ] && echo 1)"
c=$(api POST "contacts/$U/dnc/email/add" '{"reason":3,"comments":"Dolibarr"}'); keep p6-dnc-add-manual-on-unsub
c=$(api GET "contacts/$U"); keep p6-contact-after-manual
check "P6 motif d'origine conservé ($(j '[.contact.doNotContact[]?.reason]|join(",")'))" "$([ "$(j '[.contact.doNotContact[]?.reason]|join(",")')" = 1 ] && echo 1)"
# P7
c=$(api GET "contacts?where%5B0%5D%5Bcol%5D=date_added&where%5B0%5D%5Bexpr%5D=gte&where%5B0%5D%5Bval%5D=$DF&orderBy=id&orderByDir=asc&limit=100"); keep p7-created
check "P7 filtre date_added ($c, ancien exclu : $(j ".contacts|has(\"$OLD\")|not"), récent inclus : $(j ".contacts|has(\"$A\")"))" "$([ "$c" = 200 ] && [ "$(j ".contacts|has(\"$OLD\")")" = false ] && [ "$(j ".contacts|has(\"$A\")")" = true ] && echo 1)"
# P8
c=$(api GET "contacts?search=ids:$A,$U&limit=10&minimal=true"); keep p8-ids
check "P8 recherche ids: ($(j '.contacts|keys|join(",")'), attendu $A,$U)" "$([ "$(j '.contacts|keys|sort|join(",")')" = "$(printf '%s\n' "$A" "$U" | sort | paste -sd,)" ] && echo 1)"
# P9
c=$(api POST 'contacts/new' "{\"email\":\"$RUN-del@example.test\"}"); D=$(j .contact.id)
c=$(api DELETE "contacts/$D/delete"); c=$(api GET "contacts/$D"); keep p9-get-deleted; check "P9 contact supprimé → $c" "$([ "$c" = 404 ] && echo 1)"
c=$(api POST 'contacts/batch/new' "[{\"email\":\"$RUN-del@example.test\"}]"); keep p9-recreate; N=$(j '.contacts[0].id'); created+=("$N")
check "P9 recréé avec un nouvel id ($D → $N)" "$([ "$N" != "$D" ] && echo 1)"
# P10
c=$(api POST 'segments/new' "{\"name\":\"$RUN seg\",\"alias\":\"$RUN-seg\",\"isPublished\":true}"); S=$(j .list.id)
c=$(api DELETE "segments/$S/delete"); c=$(api GET "segments/$S"); keep p10-get-deleted; check "P10 segment supprimé → $c" "$([ "$c" = 404 ] && echo 1)"

ids=$(printf '%s,' "${created[@]}"); ids="${ids%,}"
c=$(api DELETE "contacts/batch/delete?ids=$ids"); echo "nettoyage contacts ($c)"
c=$(api GET 'contacts?limit=1'); echo "contacts restants : $(j .total)"
echo "Bilan : $pass OK, $fail KO — captures dans $OUT"
exit $([ "$fail" = 0 ] && echo 0 || echo 1)
