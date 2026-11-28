const storiesSection = document.querySelector("[data-stories-url]");
const storyForm = storiesSection.querySelector(".story-form");
const submitStory = storyForm.querySelector('button[type="submit"]');
const storyContent = storiesSection.querySelector("[data-stories-content]");
const storyStatus = storiesSection.querySelector("[data-stories-status]");
const storyFeedback = storiesSection.querySelector("[data-stories-feedback]");
const storiesList = storiesSection.querySelector("[data-stories-list]");
const emptyStories = storiesSection.querySelector("[data-stories-empty]");
const storiesUrl = storiesSection.dataset.storiesUrl;

async function loadStories() {
  storyStatus.hidden = false;
  storyStatus.textContent = "Loading stories…";
  try {
    const response = await fetch(storiesUrl);
    if (!response.ok) throw new Error();
    const { stories } = await response.json();
    if (!Array.isArray(stories)) throw new Error();

    for (const story of stories) {
      const article = document.createElement("article");
      const name = document.createElement("h4");
      const text = document.createElement("p");
      name.textContent = story.name;
      text.textContent = story.text;
      article.append(name, text);
      storiesList.append(article);
    }
    emptyStories.hidden = stories.length > 0;
    storyStatus.hidden = true;
    storyContent.hidden = false;
  } catch {
    storyStatus.textContent = "Story sharing is temporarily unavailable.";
  }
}

storyForm.addEventListener("submit", async event => {
  event.preventDefault();
  submitStory.disabled = true;
  storyFeedback.textContent = "Sending…";
  try {
    const response = await fetch(storiesUrl, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(Object.fromEntries(new FormData(storyForm))),
    });
    const result = await response.json();
    if (!response.ok || result.submitted !== true) {
      storyFeedback.textContent = result.error ?? "Your story could not be sent. Please try again.";
      return;
    }
    storyForm.reset();
    storyFeedback.textContent = "Thanks for sharing. Your story is waiting for a host to review.";
  } catch {
    storyFeedback.textContent = "Your story could not be sent. Please try again.";
  } finally {
    submitStory.disabled = false;
  }
});

loadStories();
