# visualizer.py - DTW-Aligned, Normalized Side-by-Side Pose Comparison Keyframe Generator
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

import cv2
import numpy as np

import config

POSE_CONNECTIONS = [
    # Torso
    (11, 12), (11, 23), (12, 24), (23, 24),
    # Arms
    (11, 13), (13, 15), (12, 14), (14, 16),
    # Legs
    (23, 25), (25, 27), (27, 29), (27, 31),
    (24, 26), (26, 28), (28, 30), (28, 32),
]


class KeyframeVisualizer:
    """
    Renders side-by-side pose comparison images strictly from FastDTW temporally aligned
    reference and student frames, framing/scaling dancers consistently across camera distances
    and aspect ratios while preserving identical landmark projection coordinates.
    """

    @staticmethod
    def _compute_dancer_crop_box(
        img_w: int,
        img_h: int,
        landmarks: List[Any],
        target_aspect: float = 0.85,
    ) -> Tuple[int, int, int, int]:
        """
        Computes a tight padded bounding box around visible body landmarks with uniform
        target aspect ratio so dancers at different camera distances scale similarly.
        """
        xs, ys = [], []
        for idx in (0, 11, 12, 13, 14, 15, 16, 23, 24, 25, 26, 27, 28, 31, 32):
            if idx < len(landmarks):
                lm = landmarks[idx]
                lx = lm[0] if isinstance(lm, (tuple, list)) else lm.x
                ly = lm[1] if isinstance(lm, (tuple, list)) else lm.y
                vis = lm[2] if (isinstance(lm, (tuple, list)) and len(lm) > 2) else 1.0
                if vis >= 0.30 and 0.0 <= lx <= 1.0 and 0.0 <= ly <= 1.0:
                    xs.append(lx * img_w)
                    ys.append(ly * img_h)

        if len(xs) < 4:
            return 0, 0, img_w, img_h

        min_x, max_x = min(xs), max(xs)
        min_y, max_y = min(ys), max(ys)
        box_h = max(60.0, (max_y - min_y) * 1.40)
        box_h = min(float(img_h), box_h)
        box_w = min(float(img_w), box_h * target_aspect)

        cx = (min_x + max_x) * 0.5
        cy = (min_y + max_y) * 0.5
        if max_y - min_y > 0:
            # Slightly bias upward for head margin
            cy = min_y + (max_y - min_y) * 0.48

        x1 = int(max(0.0, min(img_w - box_w, cx - box_w * 0.5)))
        y1 = int(max(0.0, min(img_h - box_h, cy - box_h * 0.5)))
        x2 = int(min(float(img_w), x1 + box_w))
        y2 = int(min(float(img_h), y1 + box_h))
        return x1, y1, max(x1 + 1, x2), max(y1 + 1, y2)

    @staticmethod
    def draw_skeleton_and_crop(
        bgr_img: np.ndarray,
        landmarks: List[Any],
        color: Tuple[int, int, int],
        thickness: int = 3,
        panel_w: int = 460,
        panel_h: int = 540,
    ) -> np.ndarray:
        """
        Draws pose skeleton directly in original image coordinates, then crops and letterboxes
        around the dancer into a uniform (panel_w, panel_h) panel for apples-to-apples inspection.
        """
        img = bgr_img.copy()
        h, w = img.shape[:2]

        pts: Dict[int, Tuple[int, int]] = {}
        for idx in range(min(33, len(landmarks))):
            lm = landmarks[idx]
            lx = lm[0] if isinstance(lm, (tuple, list)) else lm.x
            ly = lm[1] if isinstance(lm, (tuple, list)) else lm.y
            vis = lm[2] if (isinstance(lm, (tuple, list)) and len(lm) > 2) else 1.0
            if vis < 0.35:
                continue
            px, py = int(round(lx * w)), int(round(ly * h))
            pts[idx] = (px, py)
            cv2.circle(img, (px, py), 4, (0, 215, 255), -1)

        for p1_idx, p2_idx in POSE_CONNECTIONS:
            if p1_idx in pts and p2_idx in pts:
                cv2.line(img, pts[p1_idx], pts[p2_idx], color, thickness, cv2.LINE_AA)

        x1, y1, x2, y2 = KeyframeVisualizer._compute_dancer_crop_box(w, h, landmarks, target_aspect=panel_w / float(panel_h))
        cropped = img[y1:y2, x1:x2]
        ch, cw = cropped.shape[:2]
        if ch <= 0 or cw <= 0:
            cropped = img
            ch, cw = h, w

        scale = min(panel_w / float(cw), panel_h / float(ch))
        new_w = max(1, int(round(cw * scale)))
        new_h = max(1, int(round(ch * scale)))
        resized = cv2.resize(cropped, (new_w, new_h), interpolation=cv2.INTER_AREA)

        canvas = np.zeros((panel_h, panel_w, 3), dtype=np.uint8)
        canvas[:] = (28, 16, 36)
        ox = (panel_w - new_w) // 2
        oy = (panel_h - new_h) // 2
        canvas[oy : oy + new_h, ox : ox + new_w] = resized
        return canvas

    def generate_comparison_snapshot(
        self,
        submission_id: int,
        student_data: dict,
        reference_data: dict,
        eval_result: Optional[Dict[str, Any]] = None,
        output_dir: Optional[Path] = None,
    ) -> str:
        """
        Generates an aligned side-by-side keyframe comparison (Reference on Left, Student on Right)
        directly from FastDTW-aligned indices, or an insufficient-confidence advisory image when
        pose alignment confidence is below threshold.
        """
        if output_dir is None:
            output_dir = config.AI_REPORTS_DIR
        output_dir.mkdir(parents=True, exist_ok=True)

        metrics = (eval_result or {}).get("metrics", {})
        aligned_keyframes = metrics.get("aligned_keyframes", [])
        confidence = float(metrics.get("alignment_confidence", 0.0))
        conf_level = str(metrics.get("confidence_level", "MEDIUM"))

        s_cache = student_data.get("frame_cache", {})
        r_cache = reference_data.get("frame_cache", {})

        panel_w, panel_h = 460, 540
        ref_t_label = "N/A"
        stu_t_label = "N/A"

        chosen_pair = aligned_keyframes[0] if aligned_keyframes else None

        if (
            chosen_pair is None
            or confidence < 0.30
            or chosen_pair["s_feat_idx"] not in s_cache
            or chosen_pair["r_feat_idx"] not in r_cache
        ):
            # Render explicit low-confidence diagnostic card rather than misleading unaligned frames
            composite = np.zeros((panel_h, panel_w * 2, 3), dtype=np.uint8)
            composite[:] = (247, 242, 248)
            cv2.putText(
                composite,
                "INSUFFICIENT ALIGNMENT CONFIDENCE",
                (170, 230),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.95,
                (70, 20, 90),
                2,
                cv2.LINE_AA,
            )
            cv2.putText(
                composite,
                f"Confidence: {conf_level} ({int(confidence * 100)}%) - Instructor review recommended",
                (155, 280),
                cv2.FONT_HERSHEY_SIMPLEX,
                0.65,
                (100, 70, 110),
                2,
                cv2.LINE_AA,
            )
        else:
            _, ref_rgb, r_lm = r_cache[chosen_pair["r_feat_idx"]]
            _, stu_rgb, s_lm = s_cache[chosen_pair["s_feat_idx"]]
            ref_t_label = f"{chosen_pair['r_time_sec']:.1f}s"
            stu_t_label = f"{chosen_pair['s_time_sec']:.1f}s"

            ref_bgr = cv2.cvtColor(ref_rgb, cv2.COLOR_RGB2BGR)
            stu_bgr = cv2.cvtColor(stu_rgb, cv2.COLOR_RGB2BGR)

            ref_panel = self.draw_skeleton_and_crop(ref_bgr, r_lm, color=(0, 180, 255), thickness=3, panel_w=panel_w, panel_h=panel_h)
            stu_panel = self.draw_skeleton_and_crop(stu_bgr, s_lm, color=(80, 230, 100), thickness=3, panel_w=panel_w, panel_h=panel_h)

            # Vertical separator line
            cv2.line(stu_panel, (0, 0), (0, panel_h), (255, 255, 255), 2)
            composite = np.hstack([ref_panel, stu_panel])

        cw = composite.shape[1]
        header = np.zeros((72, cw, 3), dtype=np.uint8)
        header[:] = (60, 18, 72)
        cv2.putText(
            header,
            f"REFERENCE POSE (t={ref_t_label})",
            (24, 32),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.70,
            (255, 255, 255),
            2,
            cv2.LINE_AA,
        )
        cv2.putText(
            header,
            f"STUDENT ALIGNED (t={stu_t_label})",
            (cw // 2 + 24, 32),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.70,
            (255, 255, 255),
            2,
            cv2.LINE_AA,
        )
        cv2.putText(
            header,
            f"FastDTW Phase-Aligned Comparison  |  Alignment Confidence: {conf_level} ({int(confidence * 100)}%)",
            (24, 58),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.52,
            (225, 200, 235),
            1,
            cv2.LINE_AA,
        )

        final_image = np.vstack([header, composite])

        filename = f"comp_sub_{submission_id}.jpg"
        save_path = output_dir / filename
        cv2.imwrite(str(save_path), final_image, [cv2.IMWRITE_JPEG_QUALITY, 88])
        return f"uploads/ai_reports/{filename}"
