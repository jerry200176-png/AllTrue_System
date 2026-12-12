"""Regenerate reviewed social studies outlines for the existing #5329 catalog.

    python3 scripts/exams/build_social_catalog.py --fetch          # verify, no edits
    python3 scripts/exams/build_social_catalog.py --fetch --write  # review the diff in a PR

Source: https://www.curriculum.chc.edu.tw/years/115/schools (2026-12-12 to 13).
Each pair is a public school directory ID and its published 社會 PDF attachment ID.
Use --local DIR for saved pdftotext -raw files named SCHOOL-GRADE.raw.
No retrieval during build or page load. The only emitted data are textbook headings.
"""
import argparse
import json
import re
import subprocess
import time
import unicodedata
from collections import Counter, defaultdict
from pathlib import Path

OUTPUT = Path(__file__).resolve().parents[2] / "frontend/src/lib/socialCatalog.generated.js"
SOURCES = {
    ("翰林", 7): [(2, 82406), (3, 88029), (5, 88163), (6, 92334), (7, 89637), (8, 90773),
        (53, 84037), (54, 87274), (66, 86877), (85, 89646), (86, 90637), (87, 85519),
        (99, 93295), (102, 88959), (107, 82331), (108, 93420)],
    ("翰林", 8): [(2, 82407), (3, 88032), (4, 88050), (5, 88164), (6, 92345), (7, 91053),
        (8, 90775), (38, 88239), (39, 93059), (47, 89738), (53, 84038), (55, 90296),
        (66, 86878), (67, 85611), (75, 85843), (85, 89634), (86, 90638), (87, 85518),
        (99, 93296), (102, 88960)],
    ("康軒", 7): [(4, 88049), (39, 92572), (47, 89737), (55, 90295), (75, 85842),
                 (123, 94353), (130, 92204), (176, 87924), (207, 83452)],
    ("康軒", 8): [(26, 90137), (77, 91587), (150, 88660), (172, 83525), (176, 87927)],
    ("康軒", 9): [(4, 88051), (5, 88165), (38, 88240), (53, 84039), (54, 87276),
                 (86, 90639), (87, 85517), (107, 82341), (108, 93423), (137, 81447),
                 (150, 88661), (176, 87969), (188, 93457), (200, 87432)],
}
# Book order, not the order a school happened to teach history, geography and civics.
PART_LENGTHS = {
    ("翰林", 7): {1: (6, 6, 6), 2: (6, 6, 6)},
    ("翰林", 8): {1: (4, 2, 6, 6), 2: (6, 6, 6)},
    ("康軒", 7): {1: (6, 6, 6), 2: (6, 6, 6)},
    ("康軒", 8): {1: (6, 6, 6), 2: (6, 6, 6)},
    ("康軒", 9): {2: (2, 3, 2)},  # First semester history disagrees (11/14).
}
NUMBERS = "一二三四五六七八九"
HEADING = re.compile(
    r"第([一二三四五])篇([^篇]{1,16}?)(第[一二三四五六七八九]章|導言:)"
    r"([一-鿿、]{1,26}?)(?=[123]?[社地歷公][0-9a-zA-Z])"
)


KANG_HEADING = re.compile(
    r"第([一二三四五六])單元([一-鿿、()]{1,21}?)第([1-9])課([一-鿿、]{1,26}?)"
    r"(?=[123]?[社地歷公][0-9a-zA-Z]|[【(]第[一二三]次(?:評量|段考))"
)


def page_continuations(body):
    """Confirm only known, whole titles split across consecutive PDF pages."""
    pages = body.split("\f")
    for prev, page in zip(pages, pages[1:]):
        start = page.split("\n", 6)
        if not start[0].isdigit():
            continue
        # The first cell continues on the next page, after all other columns.
        unit = re.split(r"第([一二三四五六])單元", prev.replace("\n", ""))
        if len(unit) < 3:
            continue
        prefix = re.match(r"[一-鿿、()]{1,21}?(?=[123]?[社地歷公][0-9a-zA-Z])", unit[-1])
        if prefix:
            for end in range(2, len(start) + 1):
                yield NUMBERS.index(unit[-2]) + 1, prefix.group() + "".join(start[1:end])


def extract(text, grade, publisher="翰林", continuations=None):
    """One vote per school for each heading, even when it appears in multiple weekly rows."""
    kang = publisher == "康軒"
    space = r"[^\S\f\n]+" if kang else r"\s+"
    text = re.sub(space, "", unicodedata.normalize("NFKC", text)).replace("台", "臺")
    sections = re.split(r"115學年度第([一二])學期[" + NUMBERS[grade-1] + str(grade) + r"]年級社會", text)
    votes = defaultdict(set)
    for term, body in zip(sections[1::2], sections[2::2]):
        semester = NUMBERS.index(term) + 1
        compact = body.replace("\n", "")
        if f"教材版本{publisher}" not in compact[:480]:
            raise ValueError(f"unexpected textbook for grade {grade}, semester {semester}")
        if kang and continuations is not None:
            continuations.update((semester, part, entry) for part, entry in page_continuations(body))
        for part, heading, number, title in (KANG_HEADING if kang else HEADING).findall(compact):
            if not re.fullmatch(r"[一-鿿、]+(?:\([上中下]\))?", heading) or "章" in title:
                continue
            group = (semester, NUMBERS.index(part) + 1)
            index = int(number) if kang else (0 if number == "導言:" else NUMBERS.index(number[1]) + 1)
            label = heading.replace("(", "（").replace(")", "）")
            votes[(*group, index)].add((label, title))
    # Some plans publish a term header and a blank table. Keep the school in the
    # denominator for that semester, without inventing lessons from the other one.
    if set(sections[1::2]) != {"一", "二"}:
        raise ValueError(f"incomplete plan or wrong year/grade for grade {grade}")
    return votes


def outlines(grade, plans, publisher="翰林"):
    count = len(plans)
    if count < 5:
        raise ValueError("need at least five distinct schools")
    tally = defaultdict(Counter)
    partial = []
    semesters = PART_LENGTHS[publisher, grade]
    for text in plans.values():
        continuations = set()
        entries = extract(text, grade, publisher, continuations)
        if continuations:
            partial.append((entries, continuations))
        for key, candidates in entries.items():
            if key[0] not in semesters:
                continue
            # A page break can truncate the same title in just one of its occurrences.
            complete = [c for c in candidates if not any(c != other and c[0] == other[0]
                                                         and other[1].startswith(c[1]) for other in candidates)]
            if len(complete) == 1:
                tally[key].update(complete)
    # A page fragment can confirm an independently identified majority. A school
    # with a full (or conflicting) entry cannot contribute a second vote.
    for key, counts in tally.items():
        (label, title), direct = counts.most_common(1)[0]
        if not partial or direct * 2 <= count:
            continue
        semester, part, index = key
        full = unicodedata.normalize("NFKC", label) + f"第{index}課{title}"
        counts[label, title] += sum(key not in entries and (semester, part, full) in fragments
                                    for entries, fragments in partial)
    result = []
    for semester, lengths in semesters.items():
        parts = []
        for part, length in enumerate(lengths, 1):
            first = 0 if (publisher, grade, semester, part) == ("翰林", 7, 1, 2) else 1
            label, titles = None, []
            for index in range(first, length + 1):
                top = tally.pop((semester, part, index), Counter()).most_common(1)
                if not top or top[0][1] * 5 < count * 4:
                    raise ValueError(f"insufficient agreement for {grade}/{semester}/{part}/{index}")
                (heading, title), _ = top[0]
                if label and heading != label:
                    raise ValueError("part name changed within a book")
                label = heading
                number = f"第{index}課" if publisher == "康軒" else (f"第{NUMBERS[index - 1]}章" if index else "導言")
                titles.append(f"{number} {title}")
            unit = "單元" if publisher == "康軒" else "篇"
            parts.append([f"第{NUMBERS[part - 1]}{unit} {label}", titles])
        result.append(["Social", f"J{grade - 6}", semester, publisher, parts])
    if any(sum(v.values()) * 5 >= count * 4 for v in tally.values()):
        raise ValueError("unexpected new chapter, review book structure")
    return result


def download(attachment):
    time.sleep(1)
    url = f"https://www.curriculum.chc.edu.tw/years/115/public-attachments/{attachment}"
    pdf = subprocess.check_output(["curl", "-fsS", "--max-time", "45", "--max-filesize", "12000000", url])
    if not pdf.startswith(b"%PDF"):
        raise ValueError(f"expected published PDF {attachment}")
    return subprocess.check_output(["pdftotext", "-q", "-raw", "-", "-"], input=pdf, timeout=30).decode()


def build(local=None):
    books = []
    for (publisher, grade), sources in SOURCES.items():
        if any(len(set(ids)) != len(sources) for ids in zip(*sources)):
            raise ValueError("duplicate school or PDF")
        plans = {school: (local / f"{school}-{grade}.raw").read_text(encoding="utf8") if local else download(pdf)
                 for school, pdf in sources}
        books.extend(outlines(grade, plans, publisher))
    books.sort(key=lambda book: book[1:4])
    rows = [json.dumps(book, ensure_ascii=False) for book in books]
    return "// Generated by scripts/exams/build_social_catalog.py from public 115 school plans.\nexport default [\n  " + ",\n  ".join(rows) + ",\n];\n"


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--local", type=Path)
    mode.add_argument("--fetch", action="store_true")
    parser.add_argument("--write", action="store_true")
    args = parser.parse_args()
    result = build(args.local)
    if args.write:
        temp = OUTPUT.with_suffix(".tmp")
        temp.write_text(result, encoding="utf8")
        temp.replace(OUTPUT)
    elif not OUTPUT.exists() or OUTPUT.read_text(encoding="utf8") != result:
        raise SystemExit("Catalog has changed. Use --write and review the diff.")
