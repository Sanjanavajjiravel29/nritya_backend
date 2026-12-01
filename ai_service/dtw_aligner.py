# dtw_aligner.py - FastDTW Temporal Synchronization & Bharatanatyam Scoring Algorithm
import math
from typing import Any, Dict, List, Optional, Tuple

import numpy as np
from fastdtw import fastdtw
from scipy.spatial.distance import euclidean

import config


class DTWMovementScorer:
    """
    Performs scale-normalized, tempo-aware FastDTW temporal synchronization between
    student practice and approved instructor reference videos, computing confidence-gated
    Bharatanatyam biomechanical scores and aligned keyframe correspondences.
    """

    LOW_CONFIDENCE_THRESHOLD = 0.45

    @staticmethod
    def _build_feature_vector(f: Dict[str, Any]) -> np.ndarray:
        """
        Constructs a body-scale-invariant, translation-normalized feature vector per frame
        for FastDTW phase alignment (hip-centered keypoints + joint posture state).
        Missing occluded joints fall back cleanly to neutral canonical values without spikes.
        """
        np_pose = f.get("norm_pose", {})
        lk = np_pose.get("lk", (-0.25, 0.85))
        rk = np_pose.get("rk", (0.25, 0.85))
        la = np_pose.get("la", (-0.20, 1.55))
        ra = np_pose.get("ra", (0.20, 1.55))
        le = np_pose.get("le", (-0.60, -0.80))
        re = np_pose.get("re", (0.60, -0.80))
        lw = np_pose.get("lw", (-0.75, -0.75))
        rw = np_pose.get("rw", (0.75, -0.75))

        knee = (f["avg_knee_angle"] / 180.0) if f.get("avg_knee_angle") is not None else 0.78
        turnout = (min(2.2, f["turnout_ratio"]) / 2.2) if f.get("turnout_ratio") is not None else 0.65
        spine = min(45.0, float(f.get("spine_tilt", 0.0))) / 45.0
        l_droop = float(np.clip(f["left_elbow_droop"], -0.5, 0.5)) if f.get("left_elbow_droop") is not None else 0.0
        r_droop = float(np.clip(f["right_elbow_droop"], -0.5, 0.5)) if f.get("right_elbow_droop") is not None else 0.0
        l_elb = (f["left_elbow_angle"] / 180.0) if f.get("left_elbow_angle") is not None else 0.65
        r_elb = (f["right_elbow_angle"] / 180.0) if f.get("right_elbow_angle") is not None else 0.65

        return np.array([
            knee * 1.4,
            turnout * 1.1,
            spine * 0.8,
            l_droop,
            r_droop,
            l_elb * 0.7,
            r_elb * 0.7,
            # Normalized lower & upper body geometry (height/camera-distance invariant)
            float(np.clip(lk[0], -1.5, 1.5)) * 0.6,
            float(np.clip(rk[0], -1.5, 1.5)) * 0.6,
            float(np.clip(la[1] - lk[1], 0.0, 1.5)) * 0.5,
            float(np.clip(ra[1] - rk[1], 0.0, 1.5)) * 0.5,
            float(np.clip(le[1], -1.8, 0.5)) * 0.6,
            float(np.clip(re[1], -1.8, 0.5)) * 0.6,
            float(np.clip(lw[0], -2.0, 2.0)) * 0.5,
            float(np.clip(rw[0], -2.0, 2.0)) * 0.5,
        ], dtype=np.float32)

    @staticmethod
    def _trim_active_dance_segment(features: List[Dict[str, Any]], vectors: np.ndarray) -> Tuple[int, int]:
        """
        Trims static neutral standing intro/outro tails when a dancer pauses before starting
        or after finishing so DTW compares the active movement phase.
        """
        n = len(features)
        if n < 16:
            return 0, n

        active_flags = []
        for idx, f in enumerate(features):
            knee = f.get("avg_knee_angle")
            motion = float(np.linalg.norm(vectors[idx] - vectors[idx - 1])) if idx > 0 else 0.0
            in_stance = (knee is not None and knee < 160.0)
            active_flags.append(in_stance or motion > 0.14)

        active_indices = [i for i, flag in enumerate(active_flags) if flag]
        if len(active_indices) < max(8, int(n * 0.15)):
            return 0, n

        start_idx = max(0, active_indices[0] - 2)
        end_idx = min(n, active_indices[-1] + 3)
        if end_idx - start_idx < 10:
            return 0, n
        return start_idx, end_idx

    @staticmethod
    def _pair_confidence(sf: Dict[str, Any], rf: Dict[str, Any]) -> float:
        s_conf = float(sf.get("overall_conf", 0.0))
        r_conf = float(rf.get("overall_conf", 0.0))
        s_low = float(sf.get("lower_conf", 0.0))
        r_low = float(rf.get("lower_conf", 0.0))
        return min(s_conf, r_conf) * 0.6 + min(s_low, r_low) * 0.4

    def evaluate_movement(self, student_data: Dict[str, Any], reference_data: Dict[str, Any]) -> Dict[str, Any]:
        """
        Aligns student and reference pose sequences using FastDTW on normalized pose descriptors
        and returns scores, aligned keyframe pairs, alignment confidence, and instructor insights.
        """
        student_frames_all = student_data.get("features", [])
        ref_frames_all = reference_data.get("features", [])

        if len(student_frames_all) < 6 or len(ref_frames_all) < 6:
            raise ValueError(
                "Insufficient clear pose detections extracted from video(s) for reliable Bharatanatyam comparison."
            )

        # Build normalized sequences and trim inactive pre-roll / post-roll tails
        full_s_vecs = np.array([self._build_feature_vector(f) for f in student_frames_all])
        full_r_vecs = np.array([self._build_feature_vector(f) for f in ref_frames_all])

        s_start, s_end = self._trim_active_dance_segment(student_frames_all, full_s_vecs)
        r_start, r_end = self._trim_active_dance_segment(ref_frames_all, full_r_vecs)

        student_frames = student_frames_all[s_start:s_end]
        ref_frames = ref_frames_all[r_start:r_end]
        seq_student = full_s_vecs[s_start:s_end]
        seq_ref = full_r_vecs[r_start:r_end]

        # 1. Run FastDTW alignment on normalized sequences
        dtw_distance, warping_path = fastdtw(seq_student, seq_ref, radius=12, dist=euclidean)
        path_len = max(1, len(warping_path))
        norm_dtw_dist = float(dtw_distance / path_len)

        # 2. Collect confidence-gated biomechanical comparisons across aligned pairs
        knee_diffs: List[float] = []
        turnout_diffs: List[float] = []
        spine_diffs: List[float] = []
        elbow_droop_diffs: List[float] = []
        elbow_angle_diffs: List[float] = []
        spine_residuals: List[float] = []

        student_knee_angles: List[float] = []
        student_turnouts: List[float] = []
        student_spines: List[float] = []
        student_elbow_droops: List[float] = []

        aligned_pairs_scored: List[Dict[str, Any]] = []
        aligned_time_series: List[Dict[str, Any]] = []

        sample_step = max(1, path_len // 60)
        for p_i, (s_rel, r_rel) in enumerate(warping_path):
            sf = student_frames[s_rel]
            rf = ref_frames[r_rel]
            s_idx = int(sf.get("feat_idx", s_start + s_rel))
            r_idx = int(rf.get("feat_idx", r_start + r_rel))

            pair_vec_dist = float(euclidean(seq_student[s_rel], seq_ref[r_rel]))
            pair_conf = self._pair_confidence(sf, rf)

            # Lower-body gate (never penalize missing/occluded legs as 0%)
            if sf.get("avg_knee_angle") is not None and rf.get("avg_knee_angle") is not None:
                kd = abs(sf["avg_knee_angle"] - rf["avg_knee_angle"])
                knee_diffs.append(kd)
                student_knee_angles.append(sf["avg_knee_angle"])
                if sf.get("turnout_ratio") is not None and rf.get("turnout_ratio") is not None:
                    turnout_diffs.append(abs(sf["turnout_ratio"] - rf["turnout_ratio"]))
                    student_turnouts.append(sf["turnout_ratio"])

            # Torso / Spine gate
            sd = abs(float(sf["spine_tilt"]) - float(rf["spine_tilt"]))
            spine_diffs.append(sd)
            spine_residuals.append(float(sf["spine_tilt"]) - float(rf["spine_tilt"]))
            student_spines.append(float(sf["spine_tilt"]))

            # Upper-body arm gate
            if (
                sf.get("left_elbow_droop") is not None
                and rf.get("left_elbow_droop") is not None
                and sf.get("right_elbow_droop") is not None
                and rf.get("right_elbow_droop") is not None
            ):
                ed = (
                    abs(sf["left_elbow_droop"] - rf["left_elbow_droop"])
                    + abs(sf["right_elbow_droop"] - rf["right_elbow_droop"])
                ) * 0.5
                elbow_droop_diffs.append(ed)
                student_elbow_droops.append((sf["left_elbow_droop"] + sf["right_elbow_droop"]) * 0.5)
                if sf.get("left_elbow_angle") is not None and rf.get("left_elbow_angle") is not None:
                    ea_diff = (
                        abs(sf["left_elbow_angle"] - rf["left_elbow_angle"])
                        + abs(sf["right_elbow_angle"] - rf["right_elbow_angle"])
                    ) * 0.5
                    elbow_angle_diffs.append(ea_diff)

            # Candidate aligned keyframe quality score (prefer active dance poses, high confidence, low local distance)
            in_active_stance = 1.0 if (sf.get("avg_knee_angle") is not None and sf["avg_knee_angle"] < 155.0 and rf.get("avg_knee_angle") is not None and rf["avg_knee_angle"] < 155.0) else 0.0
            keyframe_score = pair_conf * 2.0 + in_active_stance * 1.5 - pair_vec_dist * 0.8
            aligned_pairs_scored.append({
                "s_feat_idx": s_idx,
                "r_feat_idx": r_idx,
                "s_time_sec": float(sf["time_sec"]),
                "r_time_sec": float(rf["time_sec"]),
                "pair_conf": round(pair_conf, 3),
                "pair_dist": round(pair_vec_dist, 3),
                "in_active_stance": bool(in_active_stance > 0.0),
                "rank_score": round(keyframe_score, 4),
            })

            if p_i % sample_step == 0 and len(aligned_time_series) < 60:
                aligned_time_series.append({
                    "time_sec": sf["time_sec"],
                    "ref_time_sec": rf["time_sec"],
                    "student_knee": sf.get("avg_knee_angle"),
                    "ref_knee": rf.get("avg_knee_angle"),
                    "student_spine": sf["spine_tilt"],
                    "ref_spine": rf["spine_tilt"],
                })

        # 3. Confidence Assessment
        lower_coverage = len(knee_diffs) / float(path_len)
        upper_coverage = len(elbow_droop_diffs) / float(path_len)
        mean_student_conf = float(np.mean([f["overall_conf"] for f in student_frames]))
        mean_ref_conf = float(np.mean([f["overall_conf"] for f in ref_frames]))
        pose_similarity_conf = math.exp(-0.55 * max(0.0, norm_dtw_dist - 0.35))
        alignment_confidence = float(
            np.clip(
                min(mean_student_conf, mean_ref_conf) * 0.55 + pose_similarity_conf * 0.45,
                0.0,
                1.0,
            )
        )
        confidence_level = (
            "HIGH" if alignment_confidence >= 0.70 else ("MEDIUM" if alignment_confidence >= 0.45 else "LOW")
        )
        requires_instructor_review = (
            confidence_level == "LOW" or lower_coverage < 0.25 or upper_coverage < 0.25
        )

        # 4. Biomechanical Parameter Scores (Confidence-Gated; robust against extreme outliers)
        # Araimandi Score (lower body)
        if len(knee_diffs) >= 5:
            mean_knee_diff = float(np.median(knee_diffs) * 0.5 + np.mean(knee_diffs) * 0.5)
            mean_turnout_diff = float(np.mean(turnout_diffs)) if turnout_diffs else 0.0
            raw_aramandi = 100.0 - (mean_knee_diff * 1.45) - (mean_turnout_diff * 18.0)
            aramandi_score = float(np.clip(raw_aramandi, 0.0, 100.0))
        else:
            # Insufficient lower-body landmarks: do not penalize as 0%; carry neutral score & flag for review
            aramandi_score = 50.0

        # Spine & Torso Posture Score (Huber-like softened penalty for slight phone tilt vs severe lean)
        median_spine_diff = float(np.median(spine_diffs))
        mean_abs_spine = float(np.mean(student_spines))
        posture_penalty = median_spine_diff * 2.2 + max(0.0, mean_abs_spine - config.SPINE_VERTICALITY_MAX_TILT) * 1.5
        posture_score = float(np.clip(100.0 - posture_penalty, 0.0, 100.0))

        # Arm Alignment Score (Natyarambham elbow line + elbow bend angle)
        if len(elbow_droop_diffs) >= 5:
            mean_elbow_diff = float(np.mean(elbow_droop_diffs))
            mean_elbow_angle_diff = float(np.mean(elbow_angle_diffs)) if elbow_angle_diffs else 0.0
            raw_arm = 100.0 - (mean_elbow_diff * 165.0) - (mean_elbow_angle_diff * 0.35)
            arm_alignment_score = float(np.clip(raw_arm, 0.0, 100.0))
        else:
            arm_alignment_score = 50.0

        # Balance & Core Stability Score (Robust MAD of torso residual jitter vs reference movement)
        if len(spine_residuals) >= 6:
            res_arr = np.array(spine_residuals, dtype=np.float64)
            med_res = float(np.median(res_arr))
            mad_spine = float(np.median(np.abs(res_arr - med_res)))
            frame_diffs = np.diff(np.array(student_spines, dtype=np.float64))
            jitter = float(np.median(np.abs(frame_diffs))) if len(frame_diffs) > 0 else 0.0
            stability_score = float(np.clip(100.0 - (mad_spine * 5.0 + jitter * 4.0), 0.0, 100.0))
        else:
            stability_score = 50.0

        # Timing & Tala Synchronization Score:
        # Must tolerate uniform tempo differences (linear slope s->r) & start offset,
        # while penalizing erratic cadence jitter AND mismatching poses (prevents fake 99% sync!).
        s_coords = np.array([p[0] for p in warping_path], dtype=np.float64)
        r_coords = np.array([p[1] for p in warping_path], dtype=np.float64)
        if len(warping_path) >= 4 and np.std(s_coords) > 1e-6:
            slope, intercept = np.polyfit(s_coords, r_coords, 1)
            tempo_predicted_r = slope * s_coords + intercept
            rhythm_dev_norm = float(np.mean(np.abs(r_coords - tempo_predicted_r))) / max(1.0, float(len(ref_frames)))
            # Reward linear tempo consistency (even at 0.6x or 1.5x speed!) scaled by true pose fidelity
            rhythm_consistency = max(0.0, 1.0 - (rhythm_dev_norm * 4.5))
            pose_match_factor = math.exp(-0.65 * max(0.0, norm_dtw_dist - 0.30))
            timing_sync_score = float(np.clip((0.55 * rhythm_consistency + 0.45 * pose_match_factor) * 100.0, 0.0, 100.0))
            estimated_tempo_ratio = round(float(max(0.1, slope * (len(student_frames) / max(1.0, len(ref_frames))))), 2)
        else:
            timing_sync_score = float(np.clip(math.exp(-0.65 * norm_dtw_dist) * 100.0, 0.0, 100.0))
            estimated_tempo_ratio = 1.0

        # 5. Weighted Composite Score (preserving exact config.py weights)
        overall_score = (
            config.WEIGHT_ARAMANDI * aramandi_score
            + config.WEIGHT_POSTURE * posture_score
            + config.WEIGHT_ARM_ALIGNMENT * arm_alignment_score
            + config.WEIGHT_STABILITY * stability_score
            + config.WEIGHT_TIMING_SYNC * timing_sync_score
        )

        # 6. Select Top Non-Overlapping Aligned Keyframes directly from DTW warping path
        selected_keyframes: List[Dict[str, Any]] = []
        candidates = sorted(
            [p for p in aligned_pairs_scored if p["pair_conf"] >= 0.40],
            key=lambda x: x["rank_score"],
            reverse=True,
        )
        for cand in candidates:
            if not selected_keyframes:
                selected_keyframes.append(cand)
            elif len(selected_keyframes) < 2:
                prev = selected_keyframes[0]
                if abs(cand["s_time_sec"] - prev["s_time_sec"]) >= 1.5 and abs(cand["r_time_sec"] - prev["r_time_sec"]) >= 1.5:
                    selected_keyframes.append(cand)
            else:
                break
        if not selected_keyframes and aligned_pairs_scored:
            selected_keyframes.append(max(aligned_pairs_scored, key=lambda x: x["rank_score"]))

        # 7. Pedagogical Bharatanatyam Insights
        strengths: List[str] = []
        improvements: List[str] = []

        avg_student_knee = float(np.mean(student_knee_angles)) if student_knee_angles else None
        avg_student_turnout = float(np.mean(student_turnouts)) if student_turnouts else None
        avg_student_spine = float(np.mean(student_spines)) if student_spines else 0.0
        avg_student_elbow_droop = float(np.mean(student_elbow_droops)) if student_elbow_droops else None

        if requires_instructor_review:
            improvements.append(
                f"Pose alignment confidence is {confidence_level} (lower-body visibility {int(lower_coverage*100)}%, upper-body {int(upper_coverage*100)}%). Flagged for instructor visual verification."
            )

        if avg_student_spine <= config.SPINE_VERTICALITY_MAX_TILT + 3.0:
            strengths.append("Steady spinal verticality and torso posture during aligned movement phases.")
        else:
            improvements.append(
                f"Torso leaned forward/tilted by {avg_student_spine:.1f}° on average. Keep spine upright without arching."
            )

        if avg_student_knee is not None:
            if config.ARAIMANDI_IDEAL_MIN_ANGLE <= avg_student_knee <= config.ARAIMANDI_IDEAL_MAX_ANGLE:
                strengths.append("Maintained strong Araimandi half-sitting depth in aligned stance frames.")
            elif avg_student_knee > config.ARAIMANDI_SHALLOW_THRESHOLD:
                improvements.append(
                    f"Araimandi stance was shallow (measured {avg_student_knee:.1f}° knee angle vs ideal 115–135°). Sink slightly deeper with bent knees."
                )
        else:
            improvements.append("Lower-body joints were partially occluded; knee depth could not be measured reliably.")

        if avg_student_turnout is not None:
            if avg_student_turnout >= config.TURNOUT_RATIO_IDEAL:
                strengths.append("Wide knee turnout (Muzhumandi/Araimandi diamond geometry) observed cleanly.")
            elif avg_student_turnout < config.TURNOUT_RATIO_MIN:
                improvements.append("Knees drew inward during foot strikes. Press knees outward sideways for proper Araimandi turnout.")

        if avg_student_elbow_droop is not None:
            if avg_student_elbow_droop <= config.ELBOW_DROOP_MAX_FRACTION + 0.03:
                strengths.append("Natyarambham arm line held near shoulder level cleanly.")
            else:
                improvements.append("Elbows dropped below shoulder line during movement. Keep arms lifted and rounded at shoulder level.")

        if not strengths:
            strengths.append("Clear completion of sequence segments across varying tempo.")
        if not improvements:
            improvements.append("Continue refining subtle transition crispness into third speed.")

        return {
            "overall_score": round(overall_score, 1),
            "aramandi_score": round(aramandi_score, 1),
            "posture_score": round(posture_score, 1),
            "arm_alignment_score": round(arm_alignment_score, 1),
            "stability_score": round(stability_score, 1),
            "timing_sync_score": round(timing_sync_score, 1),
            "metrics": {
                "avg_student_knee_angle": round(avg_student_knee, 1) if avg_student_knee is not None else None,
                "avg_student_turnout": round(avg_student_turnout, 2) if avg_student_turnout is not None else None,
                "avg_student_spine_tilt": round(avg_student_spine, 1),
                "dtw_normalized_distance": round(norm_dtw_dist, 3),
                "alignment_confidence": round(alignment_confidence, 3),
                "confidence_level": confidence_level,
                "requires_instructor_review": requires_instructor_review,
                "lower_body_coverage": round(lower_coverage, 3),
                "upper_body_coverage": round(upper_coverage, 3),
                "estimated_tempo_ratio": estimated_tempo_ratio,
                "student_active_window_sec": [student_frames[0]["time_sec"], student_frames[-1]["time_sec"]],
                "reference_active_window_sec": [ref_frames[0]["time_sec"], ref_frames[-1]["time_sec"]],
                "aligned_keyframes": selected_keyframes,
                "time_series_sample": aligned_time_series,
            },
            "strengths": strengths,
            "areas_for_improvement": improvements,
        }
