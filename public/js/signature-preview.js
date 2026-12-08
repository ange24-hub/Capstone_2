window.previewSignature = async function (field, file) {
    const body = new FormData();
    body.set('image', file);
    body.set('_token', field.closest('form').querySelector('[name="_token"]').value);
    const response = await fetch(field.dataset.previewUrl, {method: 'POST', body, headers: {Accept: 'application/json'}});
    if (!response.ok) {
        const result = await response.json().catch(() => ({}));
        throw new Error(result.errors?.image?.[0] || 'Unable to prepare the image. Choose another signature.');
    }
    return response.blob();
};
