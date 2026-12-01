# pose_detector.py - MediaPipe Pose Feature Extractor for Bharatanatyam Movement Analysis
import math
import cv2
import numpy as np
from typing import Any, Dict, List, Optional, Tuple

import mediapipe as mp
from mediapipe.tasks import python
from mediapipe.tasks.python import vision

import config


class PoseFeatureExtractor:
    """
    Extracts aspect-corrected, body-centered & scale-normalized biomechanical dance
    landmarks and Bharatanatyam posture time-series using MediaPipe PoseLandmarker.
    """

    VISIBILITY_THRESHOLD = 0.45

    def __init__(self, model_path: Optional[str] = None):
        if model_path is None:
            model_path = str(config.BASE_DIR / "models" / "pose_landmarker_full.task")

        base_options = python.BaseOptions(model_asset_path=model_path)
        options = vision.PoseLandmarkerOptions(
            base_options=base_options,
            running_mode=vision.RunningMode.IMAGE,
            output_segmentation_masks=False,
        )
        self.detector = vision.PoseLandmarker.create_from_options(options)

    @staticmethod
    def calculate_angle_3d(
        a: Tuple[float, float, float],
        b: Tuple[float, float, float],
        c: Tuple[float, float, float],
    ) -> float:
        """
        Calculates angle at joint B given aspect-corrected 3D coordinates A, B, C.
        Returns angle in degrees (0 to 180).
        """
        ba = np.array([a[0] - b[0], a[1] - b[1], a[2] - b[2]], dtype=np.float64)
        bc = np.array([c[0] - b[0], c[1] - b[1], c[2] - b[2]], dtype=np.float64)

        norm_ba = float(np.linalg.norm(ba))
        norm_bc = float(np.linalg.norm(bc))
        if norm_ba < 1e-6 or norm_bc < 1e-6:
            return 180.0

        cosine_angle = float(np.dot(ba, bc) / (norm_ba * norm_bc))
        cosine_angle = max(-1.0, min(1.0, cosine_angle))
        return float(np.degrees(np.arccos(cosine_angle)))

    @staticmethod
    def calculate_spine_tilt(
        mid_shoulder: Tuple[float, float, float],
        mid_hip: Tuple[float, float, float],
    ) -> float:
        """
        Calculates angle of spine vector (mid_shoulder - mid_hip) relative to true vertical (0, -1, 0)
        using 2D aspect-corrected frontal plane coordinates so depth perspective jitter does not distort lean.
        """
        dx = mid_shoulder[0] - mid_hip[0]
        dy = mid_shoulder[1] - mid_hip[1]
        norm_spine = math.hypot(dx, dy)
        if norm_spine < 1e-6:
            return 0.0

        cos_angle = max(-1.0, min(1.0, (-dy) / norm_spine))
        return float(np.degrees(np.arccos(cos_angle)))

    @staticmethod
    def _is_title_or_blank_frame(rgb_frame: np.ndarray) -> bool:
        """Detects near-solid white/black title cards or fade frames."""
        small = cv2.resize(rgb_frame, (64, 36))
        gray = cv2.cvtColor(small, cv2.COLOR_RGB2GRAY)
        mean_lum = float(np.mean(gray))
        std_lum = float(np.std(gray))
        if (mean_lum > 235.0 or mean_lum < 12.0) and std_lum < 14.0:
            return True
        return False

    @staticmethod
    def _resize_preview_rgb(rgb_frame: np.ndarray, max_h: int = 540) -> np.ndarray:
        h, w = rgb_frame.shape[:2]
        if h <= max_h:
            return rgb_frame.copy()
        scale = max_h / float(h)
        new_w = max(1, int(round(w * scale)))
        return cv2.resize(rgb_frame, (new_w, max_h), interpolation=cv2.INTER_AREA)

    def extract_video_features(
        self,
        video_path: str,
        target_fps: float = 5.0,
        max_detected_frames: int = 180,
    ) -> Dict[str, Any]:
        """
        Samples evenly across the entire video duration (up to MAX_ANALYSIS_DURATION_SEC),
        filters blank title cards, applies aspect-ratio + hip-centered scale normalization,
        and preserves indexed frames for DTW-aligned keyframe visualization.
        """
        cap = cv2.VideoCapture(video_path)
        if not cap.isOpened():
            raise FileNotFoundError(f"Could not open video file: {video_path}")

        source_fps = float(cap.get(cv2.CAP_PROP_FPS) or 30.0)
        if source_fps <= 1.0:
            source_fps = 30.0
        total_frames = int(cap.get(cv2.CAP_PROP_FRAME_COUNT) or 0)
        frame_w = int(cap.get(cv2.CAP_PROP_FRAME_WIDTH) or 640)
        frame_h = int(cap.get(cv2.CAP_PROP_FRAME_HEIGHT) or 480)
        aspect = float(frame_w) / max(1.0, float(frame_h))

        duration_sec = total_frames / source_fps if total_frames > 0 else 0.0
        # Allow analyzing longer Tatta Adavu videos evenly up to 10 minutes
        max_dur_cap = max(float(getattr(config, "MAX_ANALYSIS_DURATION_SEC", 180)), 600.0)
        effective_total_frames = (
            min(total_frames, int(round(max_dur_cap * source_fps)))
            if total_frames > 0
            else int(round(max_dur_cap * source_fps))
        )

        # Compute adaptive frame step to cover the full video evenly within max_detected_frames
        if total_frames > 0:
            adaptive_step = int(math.ceil(effective_total_frames / float(max(1, max_detected_frames))))
            fps_step = max(1, int(round(source_fps / max(1.0, target_fps))))
            frame_step = max(fps_step, adaptive_step)
        else:
            frame_step = max(1, int(round(source_fps / max(1.0, target_fps))))

        frames_features: List[Dict[str, Any]] = []
        raw_key_frames: List[Tuple[int, np.ndarray, List[Any]]] = []
        frame_cache: Dict[int, Tuple[int, np.ndarray, List[Tuple[float, float, float]]]] = {}
        blank_skipped = 0
        total_sampled_attempts = 0

        frame_idx = 0
        while cap.isOpened():
            if frame_idx >= effective_total_frames or len(frames_features) >= max_detected_frames + 30:
                break

            if frame_idx % frame_step != 0:
                grabbed = cap.grab()
                if not grabbed:
                    break
                frame_idx += 1
                continue

            ret, frame = cap.read()
            if not ret or frame is None:
                break

            total_sampled_attempts += 1
            rgb_frame = cv2.cvtColor(frame, cv2.COLOR_BGR2RGB)
            if self._is_title_or_blank_frame(rgb_frame):
                blank_skipped += 1
                frame_idx += 1
                continue

            mp_image = mp.Image(image_format=mp.ImageFormat.SRGB, data=rgb_frame)
            detection_result = self.detector.detect(mp_image)

            if detection_result.pose_landmarks and len(detection_result.pose_landmarks) > 0:
                landmarks = detection_result.pose_landmarks[0]

                def pt_metric(idx: int) -> Tuple[float, float, float]:
                    lm = landmarks[idx]
                    # Project normalized x,y into isotropic metric aspect space (width-scaled relative to height=1.0)
                    return (float(lm.x) * aspect, float(lm.y), float(lm.z) * aspect * 0.5)

                def vis(idx: int) -> float:
                    v = getattr(landmarks[idx], "visibility", None)
                    return float(v) if v is not None else 1.0

                torso_conf = min(vis(11), vis(12), vis(23), vis(24))
                upper_conf = min(vis(11), vis(12), vis(13), vis(14), vis(15), vis(16))
                lower_conf = min(vis(23), vis(24), vis(25), vis(26), vis(27), vis(28))
                overall_conf = float(np.mean([vis(i) for i in (11, 12, 13, 14, 15, 16, 23, 24, 25, 26, 27, 28)]))

                if torso_conf < 0.35:
                    frame_idx += 1
                    continue

                ls, rs = pt_metric(11), pt_metric(12)
                le, re = pt_metric(13), pt_metric(14)
                lw, rw = pt_metric(15), pt_metric(16)
                lh, rh = pt_metric(23), pt_metric(24)
                lk, rk = pt_metric(25), pt_metric(26)
                la, ra = pt_metric(27), pt_metric(28)
                lhe, rhe = pt_metric(29), pt_metric(30)

                mid_shoulder = (
                    (ls[0] + rs[0]) * 0.5,
                    (ls[1] + rs[1]) * 0.5,
                    (ls[2] + rs[2]) * 0.5,
                )
                mid_hip = (
                    (lh[0] + rh[0]) * 0.5,
                    (lh[1] + rh[1]) * 0.5,
                    (lh[2] + rh[2]) * 0.5,
                )

                torso_length = math.hypot(mid_shoulder[0] - mid_hip[0], mid_shoulder[1] - mid_hip[1])
                torso_length = max(0.05, torso_length)

                # Robust body scale combining torso and thigh length when lower body is visible
                if lower_conf >= self.VISIBILITY_THRESHOLD:
                    left_thigh = math.hypot(lh[0] - lk[0], lh[1] - lk[1])
                    right_thigh = math.hypot(rh[0] - rk[0], rh[1] - rk[1])
                    avg_thigh = (left_thigh + right_thigh) * 0.5
                    body_scale = max(0.08, 0.65 * torso_length + 0.35 * avg_thigh)
                else:
                    body_scale = max(0.08, torso_length)

                # Normalize skeletal keypoints relative to hip center & body_scale (invariant to height & camera distance)
                def norm_joint(p: Tuple[float, float, float]) -> Tuple[float, float]:
                    return (
                        round((p[0] - mid_hip[0]) / body_scale, 4),
                        round((p[1] - mid_hip[1]) / body_scale, 4),
                    )

                norm_pose = {
                    "ls": norm_joint(ls),
                    "rs": norm_joint(rs),
                    "le": norm_joint(le),
                    "re": norm_joint(re),
                    "lw": norm_joint(lw),
                    "rw": norm_joint(rw),
                    "lh": norm_joint(lh),
                    "rh": norm_joint(rh),
                    "lk": norm_joint(lk),
                    "rk": norm_joint(rk),
                    "la": norm_joint(la),
                    "ra": norm_joint(ra),
                }

                # Biomechanical metrics (gated by segment visibility so occluded frames do not emit 0% errors)
                left_knee_angle: Optional[float] = None
                right_knee_angle: Optional[float] = None
                avg_knee_angle: Optional[float] = None
                turnout_ratio: Optional[float] = None
                hip_drop_ratio: Optional[float] = None

                if lower_conf >= self.VISIBILITY_THRESHOLD:
                    # Use 2D isotropic frontal angles for knee flexion & turnout consistency across camera depth noise
                    lka = self.calculate_angle_3d((lh[0], lh[1], 0.0), (lk[0], lk[1], 0.0), (la[0], la[1], 0.0))
                    rka = self.calculate_angle_3d((rh[0], rh[1], 0.0), (rk[0], rk[1], 0.0), (ra[0], ra[1], 0.0))
                    left_knee_angle = round(lka, 2)
                    right_knee_angle = round(rka, 2)
                    avg_knee_angle = round((lka + rka) * 0.5, 2)

                    hip_span = max(0.25 * torso_length, abs(lh[0] - rh[0]))
                    knee_span = abs(lk[0] - rk[0])
                    turnout_ratio = round(knee_span / hip_span, 3)

                    mid_ankle_y = (la[1] + ra[1]) * 0.5
                    hip_drop_ratio = round((mid_ankle_y - mid_hip[1]) / body_scale, 3)

                spine_tilt = round(self.calculate_spine_tilt(mid_shoulder, mid_hip), 2)
                shoulder_dx = abs(rs[0] - ls[0])
                shoulder_dy = rs[1] - ls[1]
                shoulder_tilt = round(abs(math.degrees(math.atan2(shoulder_dy, max(0.01, shoulder_dx)))), 2)

                left_elbow_droop: Optional[float] = None
                right_elbow_droop: Optional[float] = None
                left_elbow_angle: Optional[float] = None
                right_elbow_angle: Optional[float] = None

                if upper_conf >= self.VISIBILITY_THRESHOLD:
                    left_elbow_droop = round((le[1] - ls[1]) / torso_length, 3)
                    right_elbow_droop = round((re[1] - rs[1]) / torso_length, 3)
                    left_elbow_angle = round(self.calculate_angle_3d((ls[0], ls[1], 0.0), (le[0], le[1], 0.0), (lw[0], lw[1], 0.0)), 2)
                    right_elbow_angle = round(self.calculate_angle_3d((rs[0], rs[1], 0.0), (re[0], re[1], 0.0), (rw[0], rw[1], 0.0)), 2)

                time_sec = frame_idx / source_fps
                raw_lm_tuples = [(float(lm.x), float(lm.y), float(getattr(lm, "visibility", 1.0) or 1.0)) for lm in landmarks]

                feat_idx = len(frames_features)
                feature_point = {
                    "feat_idx": feat_idx,
                    "frame_idx": frame_idx,
                    "time_sec": round(time_sec, 3),
                    "torso_conf": round(torso_conf, 3),
                    "upper_conf": round(upper_conf, 3),
                    "lower_conf": round(lower_conf, 3),
                    "overall_conf": round(overall_conf, 3),
                    "left_knee_angle": left_knee_angle,
                    "right_knee_angle": right_knee_angle,
                    "avg_knee_angle": avg_knee_angle,
                    "turnout_ratio": turnout_ratio,
                    "hip_drop_ratio": hip_drop_ratio,
                    "spine_tilt": spine_tilt,
                    "shoulder_tilt": shoulder_tilt,
                    "left_elbow_droop": left_elbow_droop,
                    "right_elbow_droop": right_elbow_droop,
                    "left_elbow_angle": left_elbow_angle,
                    "right_elbow_angle": right_elbow_angle,
                    "left_heel_y": round((lhe[1] - mid_hip[1]) / body_scale, 4),
                    "right_heel_y": round((rhe[1] - mid_hip[1]) / body_scale, 4),
                    "norm_pose": norm_pose,
                    "body_scale": round(body_scale, 4),
                    "landmarks": raw_lm_tuples,
                }
                frames_features.append(feature_point)

                # Store every sampled preview frame indexed by feat_idx for true DTW-aligned lookup
                preview_rgb = self._resize_preview_rgb(rgb_frame, max_h=540)
                frame_cache[feat_idx] = (frame_idx, preview_rgb, raw_lm_tuples)
                if len(raw_key_frames) < 40:
                    raw_key_frames.append((frame_idx, preview_rgb, raw_lm_tuples))

            frame_idx += 1

        cap.release()

        return {
            "video_path": video_path,
            "width": frame_w,
            "height": frame_h,
            "aspect_ratio": round(aspect, 4),
            "source_fps": round(source_fps, 2),
            "duration_sec": round(duration_sec, 2),
            "sampled_attempts": total_sampled_attempts,
            "blank_frames_skipped": blank_skipped,
            "sampled_frames_count": len(frames_features),
            "features": frames_features,
            "raw_key_frames": raw_key_frames,
            "frame_cache": frame_cache,
        }
