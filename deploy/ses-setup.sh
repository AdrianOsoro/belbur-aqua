#!/usr/bin/env bash
# Set up Amazon SES so the app can send password-reset emails (DEPLOYMENT.md §16), with the domain's DNS in Route 53.
#
#   deploy/ses-setup.sh billing.example.co.ke                 # region eu-west-1
#   AWS_REGION=af-south-1 deploy/ses-setup.sh billing.example.co.ke
#   deploy/ses-setup.sh billing.example.co.ke --request-production
#
# Needs the AWS CLI signed in (`aws configure`) as an administrator of the account, and the domain's hosted zone
# in Route 53. Safe to run again: each step checks what already exists. It:
#   1. creates the SES identity for the domain (Easy DKIM, 2048-bit);
#   2. adds to Route 53 the three DKIM records, a MAIL FROM subdomain (mail.<domain>: MX and SPF) and DMARC;
#   3. waits until SES says the domain is verified (DNS can take a few minutes);
#   4. creates an IAM user allowed only to send from this domain, and its SMTP password;
#   5. writes the .env lines to ses-smtp.env (readable by you only): copy them to the server's .env.
# With --request-production it also asks AWS to take the account out of the SES sandbox (a new account can only
# send to verified addresses); AWS answers by email within about a day.
set -Eeuo pipefail

DOMAIN=${1:?usage: deploy/ses-setup.sh <domain> [--request-production]}
REQUEST_PRODUCTION=${2:-}
REGION=${AWS_REGION:-eu-west-1}
MAIL_FROM="mail.$DOMAIN"
IAM_USER="belbur-ses-smtp"
OUT="ses-smtp.env"
aws() { command aws --region "$REGION" "$@"; }
say() { printf '\n==> %s\n' "$*"; }

say "Checking AWS access"
ACCOUNT=$(aws sts get-caller-identity --query Account --output text)
echo "Account $ACCOUNT, region $REGION"
aws sesv2 get-account >/dev/null || { echo "SES is not available to this account in $REGION. Try AWS_REGION=eu-west-1." >&2; exit 1; }

ZONE_ID=$(aws route53 list-hosted-zones-by-name --dns-name "$DOMAIN" --query "HostedZones[?Name=='$DOMAIN.'].Id | [0]" --output text | sed 's|/hostedzone/||')
if [ -z "$ZONE_ID" ] || [ "$ZONE_ID" = "None" ]; then
    echo "No Route 53 hosted zone for $DOMAIN. Create it (Route 53 → Hosted zones), point the domain's name servers at it, then run this again." >&2
    exit 1
fi
echo "Route 53 zone $ZONE_ID"

say "SES identity for $DOMAIN"
if ! aws sesv2 get-email-identity --email-identity "$DOMAIN" >/dev/null 2>&1; then
    aws sesv2 create-email-identity --email-identity "$DOMAIN" --dkim-signing-attributes NextSigningKeyLength=RSA_2048_BIT >/dev/null
    echo "Created."
else
    echo "Already there."
fi
aws sesv2 put-email-identity-mail-from-attributes --email-identity "$DOMAIN" --mail-from-domain "$MAIL_FROM" --behavior-on-mx-failure USE_DEFAULT_VALUE >/dev/null
# Into a variable first: set -e ignores a failed command substitution inside a here-string, so a failed call
# went on with no tokens, added 0 DKIM records and then waited 30 minutes for a verification that could not come.
dkim_tokens=$(aws sesv2 get-email-identity --email-identity "$DOMAIN" --query 'DkimAttributes.Tokens' --output text)
read -ra TOKENS <<< "$dkim_tokens"
if [ "${#TOKENS[@]}" -eq 0 ]; then
    echo "SES returned no DKIM tokens for $DOMAIN: stopping." >&2
    exit 1
fi

say "DNS records in Route 53 (DKIM, MAIL FROM, SPF, DMARC)"
changes=$(python3 - "$DOMAIN" "$MAIL_FROM" "$REGION" "${TOKENS[@]}" <<'PY'
import json, sys
domain, mail_from, region, *tokens = sys.argv[1:]
def rr(name, kind, value, ttl=1800):
    return {"Action": "UPSERT", "ResourceRecordSet": {"Name": name, "Type": kind, "TTL": ttl, "ResourceRecords": [{"Value": value}]}}
records = [rr(f"{t}._domainkey.{domain}", "CNAME", f"{t}.dkim.amazonses.com") for t in tokens]
records += [
    rr(mail_from, "MX", f"10 feedback-smtp.{region}.amazonses.com"),
    rr(mail_from, "TXT", '"v=spf1 include:amazonses.com ~all"'),
    # Report-only to start with: tighten to p=quarantine once mail is seen to pass.
    rr(f"_dmarc.{domain}", "TXT", '"v=DMARC1; p=none"'),
]
print(json.dumps({"Comment": "Belbur Aqua: SES for password-reset emails", "Changes": records}))
PY
)
aws route53 change-resource-record-sets --hosted-zone-id "$ZONE_ID" --change-batch "$changes" >/dev/null
echo "Added ${#TOKENS[@]} DKIM records, MX and SPF on $MAIL_FROM, DMARC on _dmarc.$DOMAIN."

say "Waiting for SES to verify the domain (up to 30 minutes)"
for _ in $(seq 1 60); do
    status=$(aws sesv2 get-email-identity --email-identity "$DOMAIN" --query 'DkimAttributes.Status' --output text)
    [ "$status" = "SUCCESS" ] && break
    printf '.'; sleep 30
done
echo
if [ "$status" != "SUCCESS" ]; then
    echo "Not verified yet (DKIM: $status). DNS may still be spreading: run this again later; it picks up where it left off." >&2
    exit 1
fi
echo "Verified."

say "SMTP user $IAM_USER (may only send from $DOMAIN)"
aws iam get-user --user-name "$IAM_USER" >/dev/null 2>&1 || aws iam create-user --user-name "$IAM_USER" >/dev/null
policy=$(printf '{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Action":"ses:SendRawEmail","Resource":"arn:aws:ses:%s:%s:identity/%s"}]}' "$REGION" "$ACCOUNT" "$DOMAIN")
aws iam put-user-policy --user-name "$IAM_USER" --policy-name belbur-ses-send --policy-document "$policy" >/dev/null
if [ -f "$OUT" ]; then
    echo "$OUT already exists: keeping it (delete it and the user's old access key to make new credentials)."
else
    # Into a variable first (see the DKIM tokens above): a failed call, e.g. LimitExceeded once the user holds two
    # keys, wrote an ses-smtp.env with an empty username and a password made from an empty secret.
    access_key=$(aws iam create-access-key --user-name "$IAM_USER" --query 'AccessKey.[AccessKeyId,SecretAccessKey]' --output text)
    read -r key_id secret_key <<< "$access_key"
    if [ -z "${key_id:-}" ] || [ -z "${secret_key:-}" ]; then
        echo "AWS returned no access key for $IAM_USER: stopping (delete an old key if the user already has two)." >&2
        exit 1
    fi
    umask 077
    # SES SMTP passwords are derived from the secret key (AWS: "Obtaining Amazon SES SMTP credentials").
    # The secret goes through the environment: a command-line argument is visible to every user in `ps`.
    SES_SECRET_KEY="$secret_key" python3 - "$REGION" "$DOMAIN" "$key_id" > "$OUT" <<'PY'
import base64, hashlib, hmac, os, sys
region, domain, key_id = sys.argv[1:]
secret = os.environ["SES_SECRET_KEY"]
def sign(key, msg):
    return hmac.new(key, msg.encode("utf-8"), hashlib.sha256).digest()
signature = sign(("AWS4" + secret).encode("utf-8"), "11111111")
for part in (region, "ses", "aws4_request", "SendRawEmail"):
    signature = sign(signature, part)
password = base64.b64encode(bytes([0x04]) + signature).decode("utf-8")
print(f"MAIL_MAILER=smtp\nMAIL_SCHEME=smtp\nMAIL_HOST=email-smtp.{region}.amazonaws.com\nMAIL_PORT=587")
print(f"MAIL_USERNAME={key_id}\nMAIL_PASSWORD={password}")
print(f"MAIL_FROM_ADDRESS=no-reply@{domain}\nMAIL_FROM_NAME=\"Belbur Aqua\"")
PY
    echo "Wrote $OUT (readable by you only). Copy its lines into the server's .env, run php artisan config:cache, then delete $OUT."
fi

if [ "$REQUEST_PRODUCTION" = "--request-production" ]; then
    say "Asking AWS to leave the SES sandbox"
    aws sesv2 put-account-details --production-access-enabled --mail-type TRANSACTIONAL --website-url "https://$DOMAIN" \
        --use-case-description "Password reset emails for the staff of a small water utility's billing system (about 10 a month). No marketing; recipients are our own staff." >/dev/null
    echo "Requested. AWS replies by email, usually within a day. Until then SES only sends to verified addresses."
fi

say "Done. On the server: php artisan mail:test you@$DOMAIN"
