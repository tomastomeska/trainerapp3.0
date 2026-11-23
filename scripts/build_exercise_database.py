import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor, as_completed
from pathlib import Path, PurePosixPath


ROOT = Path(__file__).resolve().parents[1]
CATALOG_DIR = ROOT / "data" / "exercise-database"
IMAGE_DIR = CATALOG_DIR / "images"
OUTPUT_FILE = CATALOG_DIR / "exercises.json"
PARTIAL_FILE = CATALOG_DIR / "exercises.partial.json"
DATASET_URL = "https://raw.githubusercontent.com/yuhonas/free-exercise-db/main/dist/exercises.json"
IMAGE_URL = "https://raw.githubusercontent.com/yuhonas/free-exercise-db/main/exercises/"
DEEPL_API = "https://api-free.deepl.com/v2"
USER_AGENT = "TrainerAppExerciseDatabase/1.0"
DEEPL_CONTEXT = "Strength and fitness exercise names and step-by-step exercise instructions."


def request_bytes(url, headers=None, timeout=90, data=None):
    request_headers = {"User-Agent": USER_AGENT}
    if headers:
        request_headers.update(headers)
    request = urllib.request.Request(url, data=data, headers=request_headers)
    with urllib.request.urlopen(request, timeout=timeout) as response:
        return response.read()


def write_json(path, value):
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary_path = path.with_suffix(path.suffix + ".tmp")
    temporary_path.write_text(
        json.dumps(value, ensure_ascii=False, separators=(",", ":")),
        encoding="utf-8",
    )
    os.replace(temporary_path, path)


def fetch_source():
    source = json.loads(request_bytes(DATASET_URL).decode("utf-8"))
    if not isinstance(source, list) or not source:
        raise RuntimeError("The public exercise source returned no usable records.")
    return source


def create_records(source):
    records = []
    seen_ids = set()
    for item in source:
        exercise_id = item.get("id")
        name = item.get("name")
        if not isinstance(exercise_id, str) or not re.fullmatch(r"[A-Za-z0-9_-]+", exercise_id):
            raise RuntimeError("The exercise source contains an invalid exercise ID.")
        if exercise_id in seen_ids:
            raise RuntimeError(f"The exercise source contains duplicate ID {exercise_id}.")
        if not isinstance(name, str) or not name.strip():
            raise RuntimeError(f"Exercise {exercise_id} has no name.")
        seen_ids.add(exercise_id)

        instructions = item.get("instructions")
        if not isinstance(instructions, list):
            instructions = []
        instructions = [step for step in instructions if isinstance(step, str) and step.strip()]
        records.append({
            "id": exercise_id,
            "name": name,
            "nameCs": None,
            "primaryMuscles": item.get("primaryMuscles", []),
            "secondaryMuscles": item.get("secondaryMuscles", []),
            "equipment": item.get("equipment", ""),
            "level": item.get("level", ""),
            "force": item.get("force", ""),
            "mechanic": item.get("mechanic", ""),
            "category": item.get("category", ""),
            "instructions": instructions,
            "instructionsCs": [None] * len(instructions),
            "images": [],
        })
    return records


def load_records(source):
    records = create_records(source)
    if not PARTIAL_FILE.exists():
        return records

    saved_records = json.loads(PARTIAL_FILE.read_text(encoding="utf-8"))
    if not isinstance(saved_records, list) or len(saved_records) != len(records):
        raise RuntimeError("The saved translation progress does not match the current dataset.")
    for current, saved in zip(records, saved_records):
        if current["id"] != saved.get("id") or current["name"] != saved.get("name"):
            raise RuntimeError("The saved translation progress does not match the current dataset.")
        if current["instructions"] != saved.get("instructions"):
            raise RuntimeError("Exercise instructions changed; remove the partial file to restart.")
        current["nameCs"] = saved.get("nameCs")
        saved_steps = saved.get("instructionsCs", [])
        if len(saved_steps) != len(current["instructions"]):
            raise RuntimeError(f"Saved translation progress is invalid for {current['id']}.")
        current["instructionsCs"] = saved_steps
    return records


def deepl_usage(auth_key):
    response = request_bytes(
        DEEPL_API + "/usage",
        headers={"Authorization": "DeepL-Auth-Key " + auth_key},
    )
    usage = json.loads(response.decode("utf-8"))
    return int(usage["character_count"]), int(usage["character_limit"])


def pending_translations(records):
    pending = []
    for record_index, record in enumerate(records):
        if record["nameCs"] is None:
            pending.append((record_index, "nameCs", None, record["name"]))
        for step_index, instruction in enumerate(record["instructions"]):
            if not record["instructionsCs"][step_index]:
                pending.append((record_index, "instructionsCs", step_index, instruction))
    return pending


def translate_batch(batch, auth_key):
    payload = json.dumps({
        "text": [task[3] for task in batch],
        "source_lang": "EN",
        "target_lang": "CS",
        "preserve_formatting": True,
        "context": DEEPL_CONTEXT,
    }, ensure_ascii=False).encode("utf-8")
    headers = {
        "Authorization": "DeepL-Auth-Key " + auth_key,
        "Content-Type": "application/json",
    }

    for attempt in range(5):
        try:
            response = request_bytes(
                DEEPL_API + "/translate",
                headers=headers,
                timeout=90,
                data=payload,
            )
            translations = json.loads(response.decode("utf-8")).get("translations", [])
            if len(translations) != len(batch):
                raise RuntimeError("DeepL returned an unexpected number of translations.")
            return [item["text"] for item in translations]
        except urllib.error.HTTPError as error:
            detail = error.read().decode("utf-8", errors="replace")
            try:
                message = json.loads(detail).get("message", detail)
            except json.JSONDecodeError:
                message = detail
            if error.code == 429 or 500 <= error.code < 600:
                if attempt < 4:
                    time.sleep(2 ** attempt)
                    continue
            raise RuntimeError(f"DeepL returned HTTP {error.code}: {message}") from error
        except urllib.error.URLError as error:
            if attempt < 4:
                time.sleep(2 ** attempt)
                continue
            raise RuntimeError(f"Could not connect to DeepL: {error.reason}") from error
    raise RuntimeError("DeepL translation failed after repeated retries.")


def apply_translations(records, batch, translations):
    for task, translated in zip(batch, translations):
        record_index, field, step_index, _ = task
        if field == "nameCs":
            translated = translated.strip()
            records[record_index][field] = (
                "" if translated.casefold() == records[record_index]["name"].strip().casefold()
                else translated
            )
        else:
            records[record_index][field][step_index] = translated.strip()


def image_source_path(item):
    images = item.get("images")
    if not isinstance(images, list) or not images:
        return None
    relative_path = PurePosixPath(str(images[0]))
    if (
        len(relative_path.parts) != 2
        or relative_path.parts[0] != item["id"]
        or not re.fullmatch(r"[0-9]+\.jpg", relative_path.parts[1], re.IGNORECASE)
    ):
        raise RuntimeError(f"Exercise {item['id']} contains an invalid image path.")
    return relative_path


def download_image(item):
    relative_path = image_source_path(item)
    if relative_path is None:
        return item["id"], None, None

    local_path = IMAGE_DIR.joinpath(*relative_path.parts)
    if local_path.is_file() and local_path.stat().st_size > 0:
        return item["id"], relative_path.as_posix(), None

    url = IMAGE_URL + "/".join(urllib.parse.quote(part, safe="") for part in relative_path.parts)
    for attempt in range(5):
        try:
            image_data = request_bytes(url, timeout=60)
            if not image_data.startswith(b"\xff\xd8"):
                raise RuntimeError(f"Image source returned invalid JPEG data for {item['id']}.")
            local_path.parent.mkdir(parents=True, exist_ok=True)
            temporary_path = local_path.with_suffix(local_path.suffix + ".tmp")
            temporary_path.write_bytes(image_data)
            os.replace(temporary_path, local_path)
            return item["id"], relative_path.as_posix(), None
        except urllib.error.HTTPError as error:
            if error.code == 429 or 500 <= error.code < 600:
                if attempt < 4:
                    time.sleep(2 ** attempt)
                    continue
            return item["id"], None, f"HTTP {error.code}"
        except (urllib.error.URLError, TimeoutError) as error:
            if attempt < 4:
                time.sleep(2 ** attempt)
                continue
            return item["id"], None, str(error)
    return item["id"], None, "repeated download failures"


def main():
    auth_key = os.environ.get("TRAINERAPP_DEEPL_AUTH_KEY", "").strip()
    if not auth_key:
        raise RuntimeError("Set TRAINERAPP_DEEPL_AUTH_KEY in the process environment.")

    CATALOG_DIR.mkdir(parents=True, exist_ok=True)
    if OUTPUT_FILE.exists():
        raise RuntimeError(f"{OUTPUT_FILE} already exists; refusing to overwrite the catalog.")

    source = fetch_source()
    records = load_records(source)
    pending = pending_translations(records)
    required_characters = sum(len(task[3]) for task in pending)
    used_characters, character_limit = deepl_usage(auth_key)
    remaining_characters = character_limit - used_characters
    print(
        f"Dataset: {len(records)} exercises; pending translation: "
        f"{required_characters:,} characters; remaining DeepL quota: {remaining_characters:,}."
    )
    if required_characters > remaining_characters:
        raise RuntimeError("The remaining DeepL quota is insufficient; no translations were sent.")

    write_json(PARTIAL_FILE, records)
    batch_size = 40
    for start in range(0, len(pending), batch_size):
        batch = pending[start:start + batch_size]
        translated = translate_batch(batch, auth_key)
        apply_translations(records, batch, translated)
        write_json(PARTIAL_FILE, records)
        completed = min(start + len(batch), len(pending))
        print(f"Translated {completed}/{len(pending)} text segments.")

    failures = []
    image_records = [item for item in source if image_source_path(item) is not None]
    with ThreadPoolExecutor(max_workers=8) as executor:
        futures = [executor.submit(download_image, item) for item in image_records]
        for index, future in enumerate(as_completed(futures), start=1):
            exercise_id, image_path, error = future.result()
            record = next(record for record in records if record["id"] == exercise_id)
            record["images"] = [image_path] if image_path else []
            if error:
                failures.append(f"{exercise_id}: {error}")
            if index % 100 == 0 or index == len(futures):
                print(f"Downloaded {index}/{len(futures)} primary images.")

    write_json(PARTIAL_FILE, records)
    if failures:
        print("Image download failures:", file=sys.stderr)
        for failure in failures:
            print(f"  {failure}", file=sys.stderr)
        raise RuntimeError("Image downloads were incomplete; rerun to retry missing images.")

    write_json(OUTPUT_FILE, records)
    PARTIAL_FILE.unlink(missing_ok=True)
    used_characters, character_limit = deepl_usage(auth_key)
    images = sum(1 for record in records if record["images"])
    print(
        f"Catalog ready: {len(records)} exercises, {images} local images, "
        f"DeepL usage {used_characters:,}/{character_limit:,} characters."
    )
    print(f"Catalog file: {OUTPUT_FILE}")


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print(f"ERROR: {error}", file=sys.stderr)
        sys.exit(1)
