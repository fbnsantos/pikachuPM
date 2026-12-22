# -*- coding: utf-8 -*-
"""Knowledge distillation para RT-DETR: em cada passo do treino, o estudante aprende também a imitar as saídas do professor na mesma imagem (depois dos aumentos).

logits    As consultas (queries) de dois modelos não se correspondem: emparelham-se por imagem (associação húngara) e, em cada par, o estudante aproxima as probabilidades
          de todas as classes e a caixa do professor, com peso igual à confiança dele. Exige as mesmas classes, pela mesma ordem.
features  Os três mapas que saem do codificador híbrido: cada canal passa a distribuição no espaço (softmax) e minimiza-se a divergência KL (channel-wise distillation).
          Quando o número de canais difere, uma convolução 1×1 adapta os do estudante; serve só no treino e não faz parte do modelo.
Não é pseudo-labeling: aqui não se escrevem anotações."""
import tr_core as core

KEEP, MIN = 100, 0.05   # consultas do professor por imagem, da confiança mais alta para a mais baixa


def feats(o):
    f = getattr(o, "last_hidden_state", None)
    f = o[0] if f is None else f
    return list(f) if isinstance(f, (list, tuple)) else [f]


def xyxy(t, b):
    return t.cat([b[..., :2] - b[..., 2:] / 2, b[..., :2] + b[..., 2:] / 2], -1)


def giou(t, a, b):
    """GIoU entre caixas correspondentes (com difusão), [x1, y1, x2, y2]."""
    area = lambda q: (q[..., 2] - q[..., 0]).clamp(min=0) * (q[..., 3] - q[..., 1]).clamp(min=0)
    wh = (t.minimum(a[..., 2:], b[..., 2:]) - t.maximum(a[..., :2], b[..., :2])).clamp(min=0)
    i = wh[..., 0] * wh[..., 1]
    u = area(a) + area(b) - i
    c = t.maximum(a[..., 2:], b[..., 2:]) - t.minimum(a[..., :2], b[..., :2])
    c = c[..., 0].clamp(min=0) * c[..., 1].clamp(min=0)
    return i / u.clamp(min=1e-9) - (c - u) / c.clamp(min=1e-9)


def cwd(t, s, p, T):
    """s, p: (B, C, H, W) do estudante e do professor."""
    if s.shape[-2:] != p.shape[-2:]:
        raise core.TrainError("os mapas do professor (%s) e do estudante (%s) têm dimensões diferentes" % (tuple(p.shape), tuple(s.shape)))
    B, C = p.shape[:2]
    a, b = (s.float().flatten(2) / T).log_softmax(-1), (p.float().flatten(2) / T).log_softmax(-1)
    return (b.exp() * (b - a)).sum() * T * T / (B * C)


def logits(t, sl, sb, tl, tb, T):
    """sl, tl: (B, Q, C); sb, tb: (B, Q, 4) centro/dimensão de 0 a 1."""
    from scipy.optimize import linear_sum_assignment
    F = t.nn.functional
    sl, sb, tl, tb = sl.float(), sb.float(), tl.float(), tb.float()
    tot, w = sl.sum() * 0, 0.0
    for i in range(sl.shape[0]):
        c = tl[i].sigmoid().max(-1).values
        k = c.topk(min(KEEP, len(c))).indices
        k = k[c[k] >= MIN]
        if not len(k):
            continue
        with t.no_grad():
            A, B = xyxy(t, sb[i]), xyxy(t, tb[i][k])
            cost = 2 * t.cdist(tl[i][k].sigmoid(), sl[i].sigmoid(), p=1) + 5 * t.cdist(tb[i][k], sb[i], p=1) - 2 * giou(t, B[:, None], A[None])
            r, q = linear_sum_assignment(cost.nan_to_num(1e6).cpu().numpy())
            r, q = t.as_tensor(r, device=sl.device), t.as_tensor(q, device=sl.device)
        g = k[r]
        v = c[g].detach()
        lc = F.binary_cross_entropy_with_logits(sl[i][q] / T, (tl[i][g] / T).sigmoid(), reduction="none").sum(-1) * T * T
        lb = 5 * (sb[i][q] - tb[i][g]).abs().sum(-1) + 2 * (1 - giou(t, xyxy(t, sb[i][q]), xyxy(t, tb[i][g])))
        tot, w = tot + (v * (lc + lb)).sum(), w + float(v.sum())
    return tot / max(w, 1.0)


class Distiller:
    def __init__(self, torch, student, teacher, cfg, dev):
        self.t, self.cfg, self.dev, self.s, self.p = torch, cfg, dev, None, None
        self.kinds = ("logits", "features") if cfg["method"] == "both" else (cfg["method"],)
        self.q = student.config.num_queries
        self.teacher = teacher.to(dev).eval()
        for x in self.teacher.parameters():
            x.requires_grad_(False)
        if "logits" in self.kinds and teacher.config.num_labels != student.config.num_labels:
            raise core.TrainError("o professor tem %d classes e o estudante %d: por logits têm de ser as mesmas" % (teacher.config.num_labels, student.config.num_labels))
        cs, ct = student.config.encoder_hidden_dim, teacher.config.encoder_hidden_dim
        self.adapt = torch.nn.ModuleList([torch.nn.Conv2d(cs, ct, 1) for _ in range(student.config.num_feature_levels)] if "features" in self.kinds and cs != ct else []).to(dev)
        if "features" in self.kinds:
            student.model.encoder.register_forward_hook(lambda m, i, o: setattr(self, "s", feats(o)))
            self.teacher.model.encoder.register_forward_hook(lambda m, i, o: setattr(self, "p", feats(o)))

    def __call__(self, x, out):
        """x: o lote que o estudante acabou de ver; out: a saída dele → (perda já com o peso, {parcelas})."""
        t, T, parts = self.t, float(self.cfg["temperature"]), {}
        with t.no_grad():
            o = self.teacher(pixel_values=x)
        if "logits" in self.kinds:   # em treino, as primeiras consultas são as de ruído (denoising): só contam as últimas num_queries
            parts["kd_logits"] = logits(t, out.logits[:, -self.q:], out.pred_boxes[:, -self.q:], o.logits, o.pred_boxes, T)
        if "features" in self.kinds:
            if len(self.s) != len(self.p):
                raise core.TrainError("o professor e o estudante têm um número diferente de mapas de características")
            s = [a(f) for a, f in zip(self.adapt, self.s)] if len(self.adapt) else self.s
            parts["kd_features"] = sum(cwd(t, a, b, T) for a, b in zip(s, self.p)) / len(s)
            self.s = self.p = None
        return float(self.cfg["weight"]) * sum(parts.values()), {k: float(v) for k, v in parts.items()}
