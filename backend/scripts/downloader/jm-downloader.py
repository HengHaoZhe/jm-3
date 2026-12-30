import asyncio
import json
import os
import sys

# Windows may default redirected output to a legacy code page. Configure the
# streams before importing jmcomic, which can install its own logging handlers.
for stream in (sys.stdout, sys.stderr):
    if hasattr(stream, "reconfigure"):
        stream.reconfigure(encoding="utf-8", errors="backslashreplace")

import jmcomic


def collect_failures(downloader):
    failures = []
    for photo, error in downloader.download_failed_photo:
        failures.append({
            "type": "chapter", "id": str(photo.photo_id),
            "title": str(photo.name), "number": str(photo.sort),
            "error": str(error), "error_type": type(error).__name__,
        })
    for image, error in downloader.download_failed_image:
        photo = image.from_photo
        failures.append({
            "type": "image", "id": str(image.filename),
            "chapter_id": str(image.aid), "page": image.index,
            "chapter_title": str(photo.name) if photo else None,
            "error": str(error), "error_type": type(error).__name__,
        })
    return failures


async def main():
    # Get album ID from Laravel
    album_id = sys.argv[1] if len(sys.argv) > 1 else None
    if not album_id:
        print("ERROR: Album ID is required.", file=sys.stderr)
        return 1
    try:
        username = os.environ.get("JM_USERNAME", "")
        password = os.environ.get("JM_PASSWORD", "")
        if bool(username) != bool(password):
            raise ValueError("Set both JM_USERNAME and JM_PASSWORD, or leave both empty.")

        option = jmcomic.JmOption.default()
        if username and password:
            option.auth["username"] = username
            option.auth["password"] = password

        # Download the album asynchronously.
        album, downloader = await jmcomic.download_album_async(album_id, option)
        # Report any failed images if available.
        if downloader.download_failed_image:
            print(
                f"WARNING: Album {album_id} downloaded "
                f"with failed images: {downloader.download_failed_image}",
                file=sys.stderr,
            )
        failures = collect_failures(downloader)
        print("JM_RESULT:" + json.dumps({"status": "completed" if downloader.all_success else "partial", "failures": failures}, ensure_ascii=False))
        return 0
    except jmcomic.PartialDownloadFailedException as e:
        downloader = e.downloader
        failures = collect_failures(downloader)
        print("JM_RESULT:" + json.dumps({"status": "partial", "failures": failures}, ensure_ascii=False))
        return 0
    except jmcomic.MissingAlbumPhotoException:
        print(
            f"ERROR: Album {album_id} was not found or is unavailable to this account "
            "on the JMComic client. Check the album ID and whether the album is "
            "accessible on the JM website.",
            file=sys.stderr,
        )
        return 1
    except Exception as e:
        # Tell Laravel that the download failed.
        print(
            f"ERROR: Failed to download album {album_id}: {e}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    exit_code = asyncio.run(main())
    sys.exit(exit_code)
