# processor.py - Shared AI movement analysis execution & queued-job sweeper
import logging
import time
from pathlib import Path
from typing import Optional

import config
import database
from pose_detector import PoseFeatureExtractor
from dtw_aligner import DTWMovementScorer
from visualizer import KeyframeVisualizer

logger = logging.getLogger("nrityahub_ai.processor")

_dtw_scorer = DTWMovementScorer()
_visualizer = KeyframeVisualizer()


def _resolve_backend_media_path(raw_path: Optional[str]) -> Path:
    if not raw_path or not str(raw_path).strip():
        raise FileNotFoundError("Media file path is empty in database.")
    p = Path(str(raw_path).strip().replace("\\", "/"))
    if not p.is_absolute():
        p = config.BACKEND_DIR / p
    return p


def fetch_job_context(submission_id: int) -> Optional[dict]:
    """
    Loads authoritative submission -> homework -> reference_video linkage from MySQL
    so a submission is never evaluated against the wrong batch's reference video.
    """
    conn = database.get_db_connection()
    cursor = conn.cursor(dictionary=True)
    cursor.execute(
        """
        SELECT s.id AS submission_id, s.homework_id, s.batch_id, s.student_id,
               s.topic, s.video_url AS student_video_path,
               h.is_ai_evaluable, h.reference_id AS hw_reference_id,
               r.video_path AS reference_video_path, r.title AS reference_title,
               a.id AS ai_id, a.reference_id AS job_reference_id, a.status AS ai_status
        FROM homework_submissions s
        JOIN homework h ON s.homework_id = h.id
        LEFT JOIN reference_videos r ON h.reference_id = r.id
        LEFT JOIN ai_movement_analyses a ON a.submission_id = s.id
        WHERE s.id = %s
        LIMIT 1
        """,
        (submission_id,),
    )
    row = cursor.fetchone()
    cursor.close()
    conn.close()
    return row


def process_submission_job(
    submission_id: int,
    pose_extractor: PoseFeatureExtractor,
    student_video_path: Optional[str] = None,
    reference_video_path: Optional[str] = None,
    reference_id: Optional[int] = None,
) -> str:
    """
    Executes MediaPipe pose extraction, FastDTW temporal alignment, and keyframe
    snapshot generation for a single submission, updating `ai_movement_analyses`.
    Returns resulting status ('COMPLETED', 'FAILED', or 'PROCESSING').
    """
    start_time = time.time()
    ctx = fetch_job_context(submission_id)
    if not ctx:
        err = f"Submission #{submission_id} or its linked homework assignment was not found."
        database.update_status(submission_id, "FAILED", error_message=err)
        return "FAILED"

    if not ctx.get("is_ai_evaluable"):
        err = "Assigned homework is not marked as AI-evaluable."
        database.update_status(submission_id, "FAILED", error_message=err)
        return "FAILED"

    auth_ref_id = ctx.get("hw_reference_id")
    if not auth_ref_id:
        err = "Homework assignment does not have a valid approved reference video linked."
        database.update_status(submission_id, "FAILED", error_message=err)
        return "FAILED"

    if reference_id and int(reference_id) != int(auth_ref_id):
        logger.warning(
            "[#%s] Requested reference_id=%s differed from homework reference_id=%s; using authoritative homework reference.",
            submission_id,
            reference_id,
            auth_ref_id,
        )

    database.create_or_get_job(submission_id, int(auth_ref_id))
    database.update_status(submission_id, "PROCESSING")

    try:
        s_raw = ctx.get("student_video_path") or student_video_path
        r_raw = ctx.get("reference_video_path") or reference_video_path

        s_path = _resolve_backend_media_path(s_raw)
        r_path = _resolve_backend_media_path(r_raw)

        if not s_path.exists():
            raise FileNotFoundError(f"Student video file not found at: {s_raw}")
        if not r_path.exists():
            raise FileNotFoundError(f"Reference video file not found at: {r_raw}")

        logger.info("[#%s] Extracting student video landmarks from %s", submission_id, s_path.name)
        student_data = pose_extractor.extract_video_features(str(s_path))

        logger.info("[#%s] Extracting reference video landmarks from %s", submission_id, r_path.name)
        reference_data = pose_extractor.extract_video_features(str(r_path))

        logger.info("[#%s] Running FastDTW movement alignment...", submission_id)
        eval_result = _dtw_scorer.evaluate_movement(student_data, reference_data)

        logger.info("[#%s] Generating pose comparison snapshot...", submission_id)
        snapshot_url = _visualizer.generate_comparison_snapshot(
            submission_id,
            student_data,
            reference_data,
            eval_result=eval_result,
        )

        duration = time.time() - start_time
        database.save_completed_analysis(submission_id, eval_result, snapshot_url, duration)
        logger.info("[#%s] Completed AI analysis in %.2fs (overall=%s%%).", submission_id, duration, eval_result["overall_score"])
        return "COMPLETED"
    except Exception as exc:
        logger.error("[#%s] AI analysis failed: %s", submission_id, exc, exc_info=True)
        database.update_status(submission_id, "FAILED", error_message=str(exc))
        return "FAILED"


def process_queued_jobs(pose_extractor: PoseFeatureExtractor, only_submission_id: Optional[int] = None) -> int:
    """
    Sweeps `ai_movement_analyses` for QUEUED jobs and processes each sequentially.
    Returns count of processed jobs.
    """
    conn = database.get_db_connection()
    cursor = conn.cursor(dictionary=True)
    if only_submission_id is not None:
        cursor.execute(
            "SELECT submission_id FROM ai_movement_analyses WHERE submission_id = %s AND status = 'QUEUED' ORDER BY id ASC",
            (only_submission_id,),
        )
    else:
        cursor.execute(
            "SELECT submission_id FROM ai_movement_analyses WHERE status = 'QUEUED' ORDER BY id ASC"
        )
    rows = cursor.fetchall()
    cursor.close()
    conn.close()

    processed = 0
    for row in rows:
        sub_id = int(row["submission_id"])
        process_submission_job(sub_id, pose_extractor=pose_extractor)
        processed += 1
    return processed
