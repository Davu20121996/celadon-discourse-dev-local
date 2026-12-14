// Reuse the decoded thumbnail. Never upload anything until the resident taps Send.
const prepared = new WeakMap();

export function preparePhoto(file, image) {
  if (file.type !== 'image/jpeg' || file.size < 512 * 1024 || prepared.has(file)) return;
  const { naturalWidth: width, naturalHeight: height } = image;
  if (!width || !height) return;
  const scale = Math.min(1, 1600 / Math.max(width, height));
  const encoding = new Promise(resolve => {
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(width * scale));
    canvas.height = Math.max(1, Math.round(height * scale));
    canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
    canvas.toBlob(blob => {
      canvas.width = canvas.height = 0;
      resolve(blob);
    }, 'image/jpeg', 0.85);
  });
  prepared.set(file, encoding.then(blob => {
    if (blob?.type !== 'image/jpeg' || !blob.size || blob.size >= file.size * 0.9) return file;
    return new File([blob], file.name, { type: blob.type, lastModified: file.lastModified });
  }).catch(() => file));
}

export async function uploadPhotos(files) {
  // Slow or unsupported encoders must not hold up a send, including on older WebViews.
  let timer;
  const deadline = new Promise(resolve => { timer = setTimeout(resolve, 200); });
  try {
    return await Promise.all(files.map(async file =>
      (await Promise.race([prepared.get(file), deadline])) ?? file
    ));
  } finally {
    clearTimeout(timer);
  }
}
