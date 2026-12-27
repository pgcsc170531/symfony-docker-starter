#!/usr/bin/env python3
"""Turn a cloned school database into a fictional one for the Edus advert.

The advert needs a **realistic** school — 700 pupils, 19 classes, 1,500 bills,
hundreds of receipts and a full term of marks — without one recognisable person
from the school whose records it was modelled on. So the data is cloned, then
every human is replaced:

    students      new names, DOB, town — siblings keep one family surname
    guardians     new names, phone numbers, email, address, occupation
    parents'      login = <phone>@edus.ng, so the new phone number signs in
    staff         new names, @<domain> emails (roles and password hashes kept)
    applications  new applicant names and guardian contacts
    notes         anything that quoted a real name is cleared

The school's own identity (name, address, motto, principal, logo, bank details)
is replaced with the fictional one passed on the command line, and the landlord
row points at the new tenant.

Usage
-----
    python3 tools/demo/anonymise_advert_school.py \
        --tenant school_beacon \
        --school-name "Beacon Model Academy" \
        --subdomain beacon \
        --domain beaconmodel.ng \
        --landlord-school-id 23

Read the docstring of `NAME POOLS` before editing the names — the pools are the
only places a human-looking string comes from.
"""
import argparse
import os
import random
import subprocess
import sys

DOCKER = os.environ.get("DOCKER_BIN", "docker")
DB_CONTAINER = os.environ.get("DEMO_DB_CONTAINER", "edus-recording-db")
DB_USER = os.environ.get("DEMO_DB_USER", "root")
DB_PASS = os.environ.get("DEMO_DB_PASS", "root")

# ── Name pools (reused from generate_demo_students.py — all synthetic) ──────
MALE_FIRST = [
    "Ibrahim", "Musa", "Yusuf", "Abdullahi", "Sani", "Umar", "Bashir", "Kabir",
    "Suleiman", "Tunde", "Emeka", "Chinedu", "Obinna", "Segun", "Ahmed", "Bala",
    "Femi", "Jibril", "Kunle", "Lukman", "Nnamdi", "Olumide", "Peter", "Sadiq",
    "Tajudeen", "Wale", "Zubairu", "Ikenna", "Ado", "Babatunde",
]
FEMALE_FIRST = [
    "Amina", "Fatima", "Hauwa", "Aisha", "Zainab", "Halima", "Mariam", "Khadija",
    "Maryam", "Bilkisu", "Ngozi", "Chioma", "Adaeze", "Chiamaka", "Yetunde",
    "Titilayo", "Funke", "Rahma", "Safiya", "Salamatu", "Hadiza", "Jamila",
    "Kaltum", "Ladi", "Olamide", "Blessing", "Chika", "Folake", "Ese", "Ruqayya",
]
SURNAMES = [
    "Bello", "Ibrahim", "Musa", "Abdullahi", "Yakubu", "Abubakar", "Mohammed",
    "Okafor", "Adeyemi", "Okonkwo", "Balogun", "Danjuma", "Eze", "Garba",
    "Hassan", "Isah", "Jibrin", "Lawal", "Mahmud", "Nasir", "Ogunleye", "Sani",
    "Tanko", "Usman", "Yusuf", "Adamu", "Bala", "Chukwu", "Dauda", "Nwosu",
]
PARENT_FIRST = [
    "Abdullahi", "Hauwa", "Musa", "Aisha", "Ibrahim", "Zainab", "Sani", "Fatima",
    "Yusuf", "Maryam", "Bello", "Halima", "Ahmed", "Khadija", "Umar", "Amina",
]
TITLES = ["Mr.", "Mrs.", "Alhaji", "Hajiya", "Dr.", "Engr.", "Mallam"]
MALE_TITLES = {"Mr.", "Alhaji", "Engr.", "Mallam"}
TOWNS = [
    "Kaduna", "Zaria", "Kafanchan", "Kano", "Katsina", "Sokoto", "Jos", "Abuja",
    "Minna", "Kontagora", "Zungeru", "Birnin Gwari",
]
STREETS = [
    "Ahmadu Bello Way", "Tafawa Balewa Road", "Yakubu Gowon Way", "Ali Akilu Road",
    "Kachia Road", "Sabon Gari Road", "Nnamdi Azikiwe Expressway", "Rigasa Road",
]
OCCUPATIONS = [
    "Trader", "Civil Servant", "Teacher", "Farmer", "Businesswoman", "Businessman",
    "Nurse", "Banker", "Driver", "Tailor", "Engineer", "Doctor", "Contractor",
]
SCHOOL_TYPES = ["primary", "nursery", "secondary"]


# ── MySQL plumbing (through the DB container — nothing to install) ──────────
def run_mysql(database, query, stdin=None):
    cmd = [DOCKER, "exec", "-i", DB_CONTAINER, "mysql", f"-u{DB_USER}", f"-p{DB_PASS}"]
    if database:
        cmd.append(database)
    if query is not None:
        cmd += ["-N", "-B", "-e", query]
    completed = subprocess.run(cmd, input=stdin, capture_output=True, text=True)
    if completed.returncode != 0:
        sys.exit(f"mysql failed: {completed.stderr.strip()}")
    return completed.stdout


def rows(database, query):
    out = run_mysql(database, query)
    return [line.split("\t") for line in out.splitlines() if line.strip()]


def q(value):
    """SQL literal."""
    if value is None:
        return "NULL"
    return "'" + str(value).replace("\\", "\\\\").replace("'", "''") + "'"


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--tenant", default="school_beacon")
    parser.add_argument("--school-name", default="Beacon Model Academy")
    parser.add_argument("--subdomain", default="beacon")
    parser.add_argument("--domain", default="beaconmodel.ng")
    parser.add_argument("--landlord-school-id", type=int, default=0)
    parser.add_argument("--address", default="12 Ahmadu Bello Way, Kaduna")
    parser.add_argument("--phone", default="08031234567")
    parser.add_argument("--email", default="info@beaconmodel.ng")
    parser.add_argument("--principal", default="Mr. Ibrahim Sani")
    parser.add_argument("--motto", default="Knowledge with Character")
    parser.add_argument("--logo", default="beacon-crest.png")
    parser.add_argument("--founded", default="2012")
    parser.add_argument("--seed", type=int, default=20261227)
    args = parser.parse_args()

    rng = random.Random(args.seed)
    db = args.tenant
    out = []

    # ── Read what is there ────────────────────────────────────────────────
    students = rows(db, "SELECT id, COALESCE(guardian_id,0), COALESCE(gender,'M') FROM student ORDER BY id")
    guardians = rows(db, "SELECT id, COALESCE(user_id,0) FROM guardian ORDER BY id")
    staff = rows(db, "SELECT id, COALESCE(user_id,0) FROM staff ORDER BY id")

    # ── Names ─────────────────────────────────────────────────────────────
    guardian_surname = {}
    for index, (gid, _uid) in enumerate(guardians):
        guardian_surname[int(gid)] = SURNAMES[index % len(SURNAMES)]

    # Phone numbers: 0803 100 0001 … — unique, in a block nobody owns.
    guardian_phone = {}
    for index, (gid, _uid) in enumerate(guardians):
        guardian_phone[int(gid)] = f"0803{1000001 + index:07d}"

    guardian_name = {}
    guardian_relation = {}
    for index, (gid, _uid) in enumerate(guardians):
        gid = int(gid)
        title = TITLES[index % len(TITLES)]
        first = PARENT_FIRST[index % len(PARENT_FIRST)]
        surname = guardian_surname[gid]
        guardian_name[gid] = f"{title} {first} {surname}"
        guardian_relation[gid] = "Father" if title in MALE_TITLES else "Mother"

    # ── Students: siblings share the family surname ───────────────────────
    for index, (sid, gid, gender) in enumerate(students):
        sid, gid = int(sid), int(gid)
        pool = FEMALE_FIRST if gender.upper() == "F" else MALE_FIRST
        first = pool[index % len(pool)]
        surname = guardian_surname.get(gid) or SURNAMES[index % len(SURNAMES)]
        year = 2011 + (index % 6)
        dob = f"{year}-{(index % 12) + 1:02d}-{(index % 27) + 1:02d}"
        town = TOWNS[index % len(TOWNS)]
        out.append(
            f"UPDATE student SET first_name={q(first)}, middle_name='', last_name={q(surname)}, "
            f"date_of_birth={q(dob)}, home_town={q(town)}, medical_conditions=NULL, "
            f"previous_school={q('Sunrise Nursery & Primary School')} WHERE id={sid};"
        )

    # ── Guardians + their logins ──────────────────────────────────────────
    for index, (gid, uid) in enumerate(guardians):
        gid, uid = int(gid), int(uid)
        phone = guardian_phone[gid]
        address = f"{4 + index % 80} {STREETS[index % len(STREETS)]}, {TOWNS[index % len(TOWNS)]}"
        occupation = OCCUPATIONS[index % len(OCCUPATIONS)]
        out.append(
            f"UPDATE guardian SET full_name={q(guardian_name[gid])}, phone_number={q(phone)}, "
            f"alternate_phone_number=NULL, email={q(phone + '@' + args.domain)}, "
            f"address={q(address)}, occupation={q(occupation)}, office_address=NULL, "
            f"relationship_to_student={q(guardian_relation[gid])} WHERE id={gid};"
        )
        if uid:
            out.append(
                f"UPDATE user SET email={q(phone + '@edus.ng')}, full_name={q(guardian_name[gid])}, "
                f"must_change_password=0 WHERE id={uid};"
            )

    # ── Staff: new names and work mailboxes ───────────────────────────────
    used_mail = set()
    for index, (sid, uid) in enumerate(staff):
        first = MALE_FIRST[index % len(MALE_FIRST)]
        surname = SURNAMES[(index * 7) % len(SURNAMES)]
        full_name = f"{TITLES[index % len(TITLES)]} {first} {surname}"
        mailbox = f"{first}.{surname}".lower()
        if mailbox in used_mail:
            mailbox += str(index)
        used_mail.add(mailbox)
        out.append(f"UPDATE staff SET phone={q('0803' + str(2000000 + index))} WHERE id={int(sid)};")
        if int(uid):
            out.append(
                f"UPDATE user SET full_name={q(full_name)}, email={q(mailbox + '@' + args.domain)}, "
                f"must_change_password=0 WHERE id={int(uid)};"
            )

    # ── Admission applications carry their own copy of the names ─────────
    applications = rows(db, "SELECT id FROM application ORDER BY id")
    for index, (app_id,) in enumerate(applications):
        pool = FEMALE_FIRST if index % 2 else MALE_FIRST
        first = pool[index % len(pool)]
        surname = SURNAMES[(index * 3) % len(SURNAMES)]
        parent = f"{TITLES[index % len(TITLES)]} {PARENT_FIRST[index % len(PARENT_FIRST)]} {surname}"
        phone = f"0803{3000001 + index:07d}"
        out.append(
            f"UPDATE application SET first_name={q(first)}, middle_name='', last_name={q(surname)}, "
            f"guardian_name={q(parent)}, guardian_phone={q(phone)}, guardian_alternate_phone=NULL, "
            f"guardian_email={q(phone + '@' + args.domain)}, guardian_occupation={q(OCCUPATIONS[index % len(OCCUPATIONS)])}, "
            f"guardian_address={q('Kaduna')}, guardian_office_address=NULL, medical_conditions=NULL "
            f"WHERE id={int(app_id)};"
        )

    # ── Free-text that could quote a real person ──────────────────────────
    out.append("UPDATE family_link_notice SET message='';")
    out.append("DELETE FROM notification_log;")

    # ── The school's own identity ─────────────────────────────────────────
    identity = {
        "name": args.school_name,
        "subdomain": args.subdomain,
        "address": args.address,
        "phone_number": args.phone,
        "email": args.email,
        "website": f"https://{args.domain}",
        "motto": args.motto,
        "principal_name": args.principal,
        "principal_title": "Principal",
        "logo_filename": args.logo,
        "founded_year": args.founded,
        "hero_tagline": "Every child known. Every naira accounted for.",
        "about_content": (
            f"{args.school_name} has been teaching in Kaduna since {args.founded}. "
            "The school keeps its books, results and parent communication in one place."
        ),
        "bank_name": "First Bank of Nigeria",
        "account_number": "0123456789",
        "account_name": args.school_name,
        "whatsapp_number": args.phone,
        "facebook_url": None,
        "twitter_url": None,
        "instagram_url": None,
        "map_embed_url": None,
    }
    sets = ", ".join(f"{column}={q(value)}" for column, value in identity.items())
    out.append(f"UPDATE school_settings SET {sets};")
    if args.landlord_school_id:
        out.append(
            f"UPDATE school_settings SET landlord_school_id={int(args.landlord_school_id)} "
            f"WHERE landlord_school_id <> {int(args.landlord_school_id)} OR landlord_school_id IS NULL;"
        )
    # Every invoice keeps its own snapshot of the school's letterhead.
    out.append(
        "UPDATE invoice SET "
        f"school_name={q(args.school_name.upper())}, school_address={q(args.address)}, "
        f"school_email={q(args.email)}, school_phone={q(args.phone)}, "
        f"school_logo={q(args.logo)} "
        "WHERE school_name IS NOT NULL OR school_logo IS NOT NULL;"
    )
    out.append(
        f"UPDATE invoice SET discount_label=REPLACE(discount_label, 'GOBARAU ACADEMY KATSINA', {q(args.school_name.upper())}) "
        "WHERE discount_label LIKE '%GOBARAU%';"
    )

    sql = "\n".join(out) + "\n"
    run_mysql(db, None, stdin=sql)

    leftover = run_mysql(db, "SELECT COUNT(*) FROM school_settings WHERE name LIKE '%GOBARAU%'")
    print(f"anonymised {len(students)} pupils, {len(guardians)} guardians, {len(staff)} staff "
          f"in {db} as “{args.school_name}”")
    print(f"wrote {len(out)} statements; school rows still naming Gobarau: {leftover.strip()}")


if __name__ == "__main__":
    main()
