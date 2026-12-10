import os
from fastapi import FastAPI, Header, HTTPException
from fastembed import TextEmbedding
from pydantic import BaseModel, Field

MODEL_NAME = os.getenv("VECTOR_EMBEDDING_MODEL", "sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2")
SERVICE_TOKEN = os.getenv("VECTOR_EMBEDDING_TOKEN", "")
embedding_model = TextEmbedding(model_name=MODEL_NAME)
app = FastAPI(title="MamePilot local embeddings", docs_url=None, redoc_url=None)


class EmbeddingRequest(BaseModel):
    texts: list[str] = Field(min_length=1, max_length=32)


@app.get("/health")
def health() -> dict[str, str]:
    return {"status": "ok", "model": MODEL_NAME}


@app.post("/embed")
def embed(
    request: EmbeddingRequest,
    authorization: str | None = Header(default=None),
) -> dict[str, list[list[float]]]:
    if SERVICE_TOKEN and authorization != f"Bearer {SERVICE_TOKEN}":
        raise HTTPException(status_code=401, detail="Invalid embedding service token")
    texts = [text.strip() for text in request.texts]
    vectors = [vector.tolist() for vector in embedding_model.embed(texts)]
    return {"vectors": vectors}
