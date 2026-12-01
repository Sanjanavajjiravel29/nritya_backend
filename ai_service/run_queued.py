# run_queued.py - CLI runner for processing queued AI movement analyses
import logging
import sys

import database
from pose_detector import PoseFeatureExtractor
from processor import process_queued_jobs, process_submission_job

logging.basicConfig(level=logging.INFO, format="%(asctime)s [%(levelname)s] %(message)s")
logger = logging.getLogger("nrityahub_ai.cli")


def main():
    database.ensure_tables()
    extractor = PoseFeatureExtractor()

    if len(sys.argv) > 1 and sys.argv[1].isdigit():
        sub_id = int(sys.argv[1])
        logger.info("Running AI analysis for submission #%s...", sub_id)
        status = process_submission_job(sub_id, pose_extractor=extractor)
        logger.info("Finished submission #%s with status=%s", sub_id, status)
    else:
        count = process_queued_jobs(pose_extractor=extractor)
        logger.info("Processed %s queued AI analysis job(s).", count)


if __name__ == "__main__":
    main()
