# main.py - FastAPI Microservice for NrityaHub AI Movement Analysis
import logging
import threading
import time
from typing import Optional
from fastapi import FastAPI, BackgroundTasks, HTTPException
from pydantic import BaseModel

import config
import database
from pose_detector import PoseFeatureExtractor
from processor import process_queued_jobs, process_submission_job

logging.basicConfig(level=logging.INFO, format="%(asctime)s [%(levelname)s] %(message)s")
logger = logging.getLogger("nrityahub_ai")

app = FastAPI(
    title="NrityaHub AI Movement Analysis Service",
    description="Automated Bharatanatyam posture and temporal alignment evaluation engine",
    version="1.1.0",
)

pose_extractor: Optional[PoseFeatureExtractor] = None
_queue_lock = threading.Lock()
_stop_event = threading.Event()


def _queue_sweeper_loop():
    """Background worker that processes any QUEUED jobs on startup and periodically."""
    while not _stop_event.is_set():
        try:
            if pose_extractor is not None:
                with _queue_lock:
                    process_queued_jobs(pose_extractor)
        except Exception as exc:
            logger.error("Queue sweeper error: %s", exc, exc_info=True)
        _stop_event.wait(10.0)


@app.on_event("startup")
def startup_event():
    global pose_extractor
    logger.info("Initializing database schema...")
    database.ensure_tables()
    logger.info("Loading MediaPipe Pose Landmarker...")
    pose_extractor = PoseFeatureExtractor()
    sweeper = threading.Thread(target=_queue_sweeper_loop, daemon=True)
    sweeper.start()
    logger.info("NrityaHub AI Service initialized with background queue worker.")


@app.on_event("shutdown")
def shutdown_event():
    _stop_event.set()


class AnalyzeRequest(BaseModel):
    submission_id: int
    reference_id: int
    student_video_path: Optional[str] = None
    reference_video_path: Optional[str] = None
    category: Optional[str] = "Tatta Adavu"
    callback_url: Optional[str] = None


def process_video_analysis(request: AnalyzeRequest):
    if pose_extractor is None:
        logger.error("Pose extractor is not initialized.")
        database.update_status(request.submission_id, "FAILED", error_message="AI pose extractor failed to initialize.")
        return
    with _queue_lock:
        process_submission_job(
            submission_id=request.submission_id,
            pose_extractor=pose_extractor,
            student_video_path=request.student_video_path,
            reference_video_path=request.reference_video_path,
            reference_id=request.reference_id,
        )


@app.get("/health")
def health():
    return {
        "status": "healthy",
        "service": "NrityaHub AI Movement Analysis",
        "version": "1.1.0",
        "database": "connected",
    }


@app.post("/analyze")
def analyze(req: AnalyzeRequest, background_tasks: BackgroundTasks):
    existing = database.get_analysis_by_submission(req.submission_id)
    if existing and str(existing.get("status", "")).upper() == "PROCESSING":
        return {
            "success": True,
            "message": f"AI analysis for submission #{req.submission_id} is already processing.",
            "job_id": existing["id"],
            "status": "PROCESSING",
        }

    job_id = database.create_or_get_job(req.submission_id, req.reference_id)
    background_tasks.add_task(process_video_analysis, req)
    return {
        "success": True,
        "message": f"AI analysis job queued for submission #{req.submission_id}.",
        "job_id": job_id,
        "status": "QUEUED",
    }


@app.get("/analysis/{submission_id}")
def get_analysis(submission_id: int):
    row = database.get_analysis_by_submission(submission_id)
    if not row:
        raise HTTPException(status_code=404, detail="No AI analysis found for this submission.")
    return {
        "success": True,
        "analysis": row,
    }


if __name__ == "__main__":
    import uvicorn
    uvicorn.run(app, host=config.SERVICE_HOST, port=config.SERVICE_PORT)
